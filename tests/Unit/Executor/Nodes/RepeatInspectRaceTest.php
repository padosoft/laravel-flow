<?php

declare(strict_types=1);

namespace Padosoft\LaravelFlow\Tests\Unit\Executor\Nodes;

use Illuminate\Support\Facades\DB;
use Padosoft\LaravelFlow\Contracts\DefinitionRepository;
use Padosoft\LaravelFlow\Contracts\NodeChildRepository;
use Padosoft\LaravelFlow\Executor\Repeat\RepeatCoordinator;
use Padosoft\LaravelFlow\Executor\Repeat\RepeatSpec;
use Padosoft\LaravelFlow\Executor\State\RunState;
use Padosoft\LaravelFlow\FlowEngine;
use Padosoft\LaravelFlow\Graph\GraphDefinition;
use Padosoft\LaravelFlow\Graph\GraphNode;
use Padosoft\LaravelFlow\Node\NodeContext;
use Padosoft\LaravelFlow\Tests\Fixtures\GraphNodes\PollStatusNode;
use Padosoft\LaravelFlow\Tests\Unit\Persistence\PersistenceTestCase;

/**
 * Queued inspect must not treat a later ledger row as the child that just
 * finished when the join has already advanced.
 */
final class RepeatInspectRaceTest extends PersistenceTestCase
{
    protected function defineEnvironment($app): void
    {
        parent::defineEnvironment($app);
        $app['config']->set('queue.default', 'sync');
        $app['config']->set('laravel-flow.persistence.enabled', true);
        $app['config']->set('laravel-flow.queue.lock_store', 'file');
        $app['config']->set('laravel-flow.nodes.handlers', [PollStatusNode::class]);
    }

    protected function setUp(): void
    {
        parent::setUp();
        $this->migrateFlowTables();
        PollStatusNode::$invocations = 0;

        $repository = $this->app->make(DefinitionRepository::class);
        $stored = $repository->createDraft('poller', new GraphDefinition([new GraphNode('poll', 'test.poll')], []));
        $repository->publish('poller', $stored->version);
    }

    public function test_inspect_pauses_when_join_advanced_before_fail_policy(): void
    {
        $this->assertInspectPausesAfterJoinAdvance('fail', [
            'op' => 'and',
            'items' => [['field' => 'poll.status', 'operator' => 'eq', 'value' => 'published']],
        ]);
    }

    public function test_inspect_pauses_when_join_advanced_before_until(): void
    {
        $this->assertInspectPausesAfterJoinAdvance('iterate', [
            'op' => 'and',
            'items' => [['field' => 'attempt', 'operator' => 'eq', 'value' => 0]],
        ]);
    }

    /**
     * @param  array<string, mixed>  $until
     */
    private function assertInspectPausesAfterJoinAdvance(string $onChildFailure, array $until): void
    {
        $graph = new GraphDefinition([
            new GraphNode('repeat', 'flow.repeat', [
                'flow' => 'poller',
                'input' => ['attempt' => 0, 'readyAfter' => 9],
                'until' => $until,
                'maxIterations' => 4,
                'carry' => 'output',
                'onChildFailure' => $onChildFailure,
                'delaySeconds' => 0,
            ]),
        ], []);

        $runId = $this->app->make(FlowEngine::class)->dispatchGraph($graph, []);
        $this->assertSame(RunState::Failed->value, DB::table('flow_runs')->where('id', $runId)->value('status'));

        $child = DB::table('flow_node_children')->where('run_id', $runId)->where('child_index', 0)->first();
        $this->assertNotNull($child);

        DB::table('flow_node_children')->where('run_id', $runId)->where('child_index', '>', 0)->delete();
        DB::table('flow_node_children')->where('id', $child->id)->update([
            'status' => 'running',
            'outputs' => null,
            'finished_at' => null,
        ]);
        DB::table('flow_runs')->where('id', $runId)->update(['status' => 'paused', 'finished_at' => null]);
        DB::table('flow_run_nodes')->where('run_id', $runId)->where('node_id', 'repeat')->update([
            'status' => 'paused',
            'finished_at' => null,
            'error_class' => null,
            'error_message' => null,
        ]);

        $children = $this->app->make(NodeChildRepository::class);
        $stale = $children->forParent($runId, 'repeat');

        $children->completeChild((string) $child->child_run_id, 'succeeded', ['poll' => ['attempt' => 1, 'status' => 'unknown', 'readyAfter' => 9]], new \DateTimeImmutable);
        $children->recordPending($runId, 'repeat', 1, 'poller', null, ['attempt' => 0]);
        $children->claimNextPending($runId, 'repeat', new \DateTimeImmutable);

        $spec = RepeatSpec::fromInputs($graph->node('repeat')->config, 100, 86400, 50);
        $decision = $this->app->make(RepeatCoordinator::class)->inspect($spec, $stale);

        $this->assertSame('paused', $decision['kind']);

        $result = $this->app->make(RepeatCoordinator::class)->advanceQueued(
            new NodeContext($runId, 'graph', 'repeat', $graph->node('repeat')->config, queued: true),
            $spec,
            $graph,
        );

        $this->assertTrue($result->paused);
        $this->assertFalse($result->success && ($result->outputs['status'] ?? null) === 'satisfied');
        $this->assertNotSame('failed', DB::table('flow_run_nodes')->where('run_id', $runId)->where('node_id', 'repeat')->value('status'));
    }
}
