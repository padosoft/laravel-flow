<?php

declare(strict_types=1);

namespace Padosoft\LaravelFlow\Tests\Unit\Executor\Nodes;

use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Padosoft\LaravelFlow\Contracts\DefinitionRepository;
use Padosoft\LaravelFlow\Executor\JoinCoordinator;
use Padosoft\LaravelFlow\Executor\State\RunState;
use Padosoft\LaravelFlow\FlowEngine;
use Padosoft\LaravelFlow\Graph\GraphDefinition;
use Padosoft\LaravelFlow\Graph\GraphNode;
use Padosoft\LaravelFlow\Tests\Fixtures\GraphNodes\PauseOnSecondPollNode;
use Padosoft\LaravelFlow\Tests\Fixtures\GraphNodes\PollStatusNode;
use Padosoft\LaravelFlow\Tests\Unit\Persistence\PersistenceTestCase;

final class RepeatNodeTimerQueuedTest extends PersistenceTestCase
{
    protected function defineEnvironment($app): void
    {
        parent::defineEnvironment($app);
        $app['config']->set('queue.default', 'sync');
        $app['config']->set('laravel-flow.persistence.enabled', true);
        $app['config']->set('laravel-flow.queue.lock_store', 'file');
        $app['config']->set('laravel-flow.executor.max_inline_delay_seconds', 0);
        $app['config']->set('laravel-flow.nodes.handlers', [PollStatusNode::class, PauseOnSecondPollNode::class]);
    }

    protected function setUp(): void
    {
        parent::setUp();
        $this->migrateFlowTables();
        PollStatusNode::$invocations = 0;
        PauseOnSecondPollNode::$invocations = 0;
        Carbon::setTestNow('2026-12-31 10:00:00');

        $repository = $this->app->make(DefinitionRepository::class);
        $poller = $repository->createDraft('poller', new GraphDefinition([new GraphNode('poll', 'test.poll')], []));
        $repository->publish('poller', $poller->version);
        $pause = $repository->createDraft('pause-second', new GraphDefinition([new GraphNode('poll', 'test.pause_second')], []));
        $repository->publish('pause-second', $pause->version);
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    public function test_queued_delay_reopens_the_repeat_node_when_the_timer_is_due(): void
    {
        $runId = $this->app->make(FlowEngine::class)->dispatchGraph($this->delayGraph('poller', 2), []);

        $node = DB::table('flow_run_nodes')->where('run_id', $runId)->where('node_id', 'repeat')->first();
        $this->assertSame('paused', $node->status);
        $this->assertNotNull($node->resume_at);
        $this->assertSame(1, PollStatusNode::$invocations);

        Carbon::setTestNow('2026-12-31 10:00:02');
        Artisan::call('flow:resume-due-timers', ['--sync' => true]);

        $run = DB::table('flow_runs')->where('id', $runId)->first();
        $this->assertSame(RunState::Succeeded->value, $run->status);
        $this->assertSame(2, PollStatusNode::$invocations);
        $this->assertSame(2, DB::table('flow_node_children')->where('run_id', $runId)->count());
    }

    public function test_sweeper_does_not_advance_while_a_child_is_paused_after_a_delay(): void
    {
        $runId = $this->app->make(FlowEngine::class)->dispatchGraph($this->delayGraph('pause-second', 9), []);

        $this->assertSame(1, PauseOnSecondPollNode::$invocations);
        Carbon::setTestNow('2026-12-31 10:00:02');
        Artisan::call('flow:resume-due-timers', ['--sync' => true]);

        $this->assertSame(2, PauseOnSecondPollNode::$invocations);
        $node = DB::table('flow_run_nodes')->where('run_id', $runId)->where('node_id', 'repeat')->first();
        $this->assertSame('paused', $node->status);
        $this->assertNull($node->resume_at);

        Artisan::call('flow:resume-due-timers', ['--sync' => true]);

        $this->assertSame(2, PauseOnSecondPollNode::$invocations);
        $this->assertSame(2, DB::table('flow_node_children')->where('run_id', $runId)->count());
        $this->assertSame('paused', DB::table('flow_runs')->where('id', $runId)->value('status'));
    }

    public function test_crash_between_complete_child_and_advance_recovers_from_the_ledger(): void
    {
        $runId = $this->app->make(FlowEngine::class)->dispatchGraph($this->delayGraph('poller', 2, delaySeconds: 0), []);
        $this->assertSame(RunState::Succeeded->value, DB::table('flow_runs')->where('id', $runId)->value('status'));

        $parent = DB::table('flow_runs')->where('definition_name', 'graph')->orderByDesc('created_at')->first();
        $this->assertNotNull($parent);

        $child = DB::table('flow_node_children')->where('run_id', $runId)->where('child_index', 0)->first();
        $this->assertNotNull($child);

        DB::table('flow_node_children')->where('run_id', $runId)->where('child_index', 1)->delete();
        DB::table('flow_runs')->where('id', $runId)->update(['status' => 'paused', 'finished_at' => null]);
        DB::table('flow_run_nodes')->where('run_id', $runId)->where('node_id', 'repeat')->update([
            'status' => 'paused',
            'finished_at' => null,
            'resume_at' => null,
        ]);
        PollStatusNode::$invocations = 1;

        $join = $this->app->make(JoinCoordinator::class)->childCompleted((string) $child->child_run_id, 'succeeded', ['poll' => ['status' => 'unknown', 'attempt' => 1]]);

        $this->assertNotNull($join);
        $this->assertSame('succeeded', $join->parentState->value);
        $this->assertSame(2, DB::table('flow_node_children')->where('run_id', $runId)->count());
        $this->assertSame(2, PollStatusNode::$invocations);
    }

    private function delayGraph(string $flow, int $readyAfter, int $delaySeconds = 1): GraphDefinition
    {
        return new GraphDefinition([
            new GraphNode('repeat', 'flow.repeat', [
                'flow' => $flow,
                'input' => ['attempt' => 0, 'readyAfter' => $readyAfter],
                'until' => ['op' => 'and', 'items' => [['field' => 'poll.status', 'operator' => 'eq', 'value' => 'published']]],
                'maxIterations' => 4,
                'carry' => 'output',
                'delaySeconds' => $delaySeconds,
            ]),
        ], []);
    }
}
