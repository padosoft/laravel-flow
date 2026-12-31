<?php

declare(strict_types=1);

namespace Padosoft\LaravelFlow\Tests\Unit\Executor\Nodes;

use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Padosoft\LaravelFlow\Contracts\DefinitionRepository;
use Padosoft\LaravelFlow\Executor\State\RunState;
use Padosoft\LaravelFlow\FlowEngine;
use Padosoft\LaravelFlow\Graph\GraphDefinition;
use Padosoft\LaravelFlow\Graph\GraphNode;
use Padosoft\LaravelFlow\Tests\Fixtures\GraphNodes\PollStatusNode;
use Padosoft\LaravelFlow\Tests\Unit\Persistence\PersistenceTestCase;

final class RepeatNodeQueuedTest extends PersistenceTestCase
{
    protected function defineEnvironment($app): void
    {
        parent::defineEnvironment($app);
        $app['config']->set('queue.default', 'database');
        $app['config']->set('queue.connections.database', [
            'after_commit' => false,
            'connection' => 'testing',
            'driver' => 'database',
            'queue' => 'default',
            'retry_after' => 90,
            'table' => 'jobs',
        ]);
        $app['config']->set('laravel-flow.persistence.enabled', true);
        $app['config']->set('laravel-flow.executor.lock_store', 'file');
        $app['config']->set('laravel-flow.nodes.handlers', [PollStatusNode::class]);
    }

    protected function setUp(): void
    {
        parent::setUp();
        $this->migrateFlowTables();
        PollStatusNode::$invocations = 0;
        $this->createJobsTable();
        Carbon::setTestNow('2026-12-31 10:00:00');

        $repository = $this->app->make(DefinitionRepository::class);
        $stored = $repository->createDraft('poller', new GraphDefinition([new GraphNode('poll', 'test.poll')], []));
        $repository->publish('poller', $stored->version);
    }

    protected function tearDown(): void
    {
        Schema::dropIfExists('jobs');
        Carbon::setTestNow();
        parent::tearDown();
    }

    public function test_queued_repeat_runs_iterations_until_satisfied(): void
    {
        $graph = new GraphDefinition([
            new GraphNode('repeat', 'flow.repeat', [
                'flow' => 'poller',
                'input' => ['attempt' => 0, 'readyAfter' => 2],
                'until' => ['op' => 'and', 'items' => [['field' => 'poll.status', 'operator' => 'eq', 'value' => 'published']]],
                'maxIterations' => 4,
                'carry' => 'output',
            ]),
        ], []);

        $runId = $this->app->make(FlowEngine::class)->dispatchGraph($graph, []);
        $this->drainQueue();

        $run = DB::table('flow_runs')->where('id', $runId)->first();
        $this->assertSame(RunState::Succeeded->value, $run->status);
        $this->assertSame(2, PollStatusNode::$invocations);
        $this->assertSame(2, DB::table('flow_node_children')->where('run_id', $runId)->count());
    }

    public function test_queued_resume_does_not_duplicate_an_iteration(): void
    {
        $graph = new GraphDefinition([
            new GraphNode('repeat', 'flow.repeat', [
                'flow' => 'poller',
                'input' => ['attempt' => 0, 'readyAfter' => 2],
                'until' => ['op' => 'and', 'items' => [['field' => 'poll.status', 'operator' => 'eq', 'value' => 'published']]],
                'maxIterations' => 4,
                'carry' => 'output',
            ]),
        ], []);

        $runId = $this->app->make(FlowEngine::class)->dispatchGraph($graph, []);
        $this->drainQueue();
        $this->drainQueue();

        $this->assertSame(2, DB::table('flow_node_children')->where('run_id', $runId)->count());
        $this->assertSame(2, PollStatusNode::$invocations);
    }

    private function drainQueue(): void
    {
        for ($i = 0; $i < 200 && DB::table('jobs')->count() > 0; $i++) {
            Artisan::call('queue:work', ['connection' => 'database', '--once' => true, '--queue' => 'default']);
        }
    }

    private function createJobsTable(): void
    {
        Schema::dropIfExists('jobs');
        Schema::create('jobs', static function (Blueprint $table): void {
            $table->id();
            $table->string('queue')->index();
            $table->longText('payload');
            $table->unsignedTinyInteger('attempts');
            $table->unsignedInteger('reserved_at')->nullable();
            $table->unsignedInteger('available_at');
            $table->unsignedInteger('created_at');
        });
    }
}
