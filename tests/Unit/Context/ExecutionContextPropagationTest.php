<?php

declare(strict_types=1);

namespace Padosoft\LaravelFlow\Tests\Unit\Context;

use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Testing\Fakes\QueueFake;
use Padosoft\LaravelFlow\Context\NullContextResolver;
use Padosoft\LaravelFlow\Contracts\ExecutionContextResolver;
use Padosoft\LaravelFlow\Executor\State\RunState;
use Padosoft\LaravelFlow\FlowEngine;
use Padosoft\LaravelFlow\FlowExecutionOptions;
use Padosoft\LaravelFlow\Graph\Connection;
use Padosoft\LaravelFlow\Graph\GraphDefinition;
use Padosoft\LaravelFlow\Graph\GraphNode;
use Padosoft\LaravelFlow\Models\FlowRunRecord;
use Padosoft\LaravelFlow\Tests\Fixtures\Context\RecordingContextResolver;
use Padosoft\LaravelFlow\Tests\Fixtures\GraphNodes\ContextProbeNode;
use Padosoft\LaravelFlow\Tests\Fixtures\GraphNodes\TimerNode;
use Padosoft\LaravelFlow\Tests\Unit\Persistence\PersistenceTestCase;

final class ExecutionContextPropagationTest extends PersistenceTestCase
{
    protected function defineEnvironment($app): void
    {
        parent::defineEnvironment($app);
        $app['config']->set('database.connections.tenant', [
            'database' => ':memory:',
            'driver' => 'sqlite',
            'foreign_key_constraints' => true,
            'prefix' => '',
        ]);
        $app['config']->set('queue.default', 'sync');
        $app['config']->set('laravel-flow.persistence.enabled', true);
        $app['config']->set('laravel-flow.nodes.handlers', [ContextProbeNode::class]);
        $app['config']->set('laravel-flow.context_resolver', RecordingContextResolver::class);
    }

    protected function setUp(): void
    {
        parent::setUp();
        $this->migrateFlowTables();
        RecordingContextResolver::reset();
        ContextProbeNode::$seen = [];
    }

    private function graph(): GraphDefinition
    {
        return new GraphDefinition(
            [new GraphNode('a', 'test.context_probe'), new GraphNode('b', 'test.context_probe')],
            [new Connection('a', 'out', 'b', 'in')],
        );
    }

    public function test_dispatch_captures_context_once_and_jobs_restore_it(): void
    {
        RecordingContextResolver::$captured = ['tenant' => 'acme'];

        $runId = $this->app->make(FlowEngine::class)->dispatchGraph($this->graph(), []);

        $this->assertSame(['tenant' => 'acme'], FlowRunRecord::query()->findOrFail($runId)->execution_context);
        $this->assertSame([['tenant' => 'acme']], array_values(array_unique(RecordingContextResolver::$restored, SORT_REGULAR)));
        // coordinator passes + two node jobs
        $this->assertGreaterThanOrEqual(3, count(RecordingContextResolver::$restored));
        $this->assertSame(RunState::Succeeded->value, FlowRunRecord::query()->findOrFail($runId)->status);
    }

    public function test_node_job_restores_context_before_reading_the_run(): void
    {
        // The flow tables exist on BOTH connections, but the run is created on
        // the "tenant" one only: every job succeeds only if restore() switches
        // the default connection before its first query.
        DB::setDefaultConnection('tenant');
        $this->app['config']->set('database.default', 'tenant');
        $this->migrateFlowTables();
        RecordingContextResolver::$captured = ['connection' => 'tenant'];

        Queue::fake();
        $runId = $this->app->make(FlowEngine::class)->dispatchGraph($this->graph(), []);

        // Back to the landlord connection: nothing about this run lives here.
        DB::setDefaultConnection('testing');
        $this->app['config']->set('database.default', 'testing');
        $this->assertNull(FlowRunRecord::query()->find($runId));

        $this->drainFakeQueue();

        $status = DB::connection('tenant')->table('flow_runs')->where('id', $runId)->value('status');
        $this->assertSame(RunState::Succeeded->value, $status);
        $this->assertSame('testing', DB::getDefaultConnection(), 'restore() must undo the switch');
    }

    public function test_node_handlers_see_run_input_context_and_metadata(): void
    {
        RecordingContextResolver::$captured = ['tenant' => 'acme'];

        $this->app->make(FlowEngine::class)->dispatchGraph(
            $this->graph(),
            ['persona_id' => 5],
            FlowExecutionOptions::make(metadata: ['automazione_id' => 7]),
        );

        foreach (['a', 'b'] as $id) {
            $this->assertSame(['persona_id' => 5], ContextProbeNode::$seen[$id]->runInput, $id);
            $this->assertSame(['tenant' => 'acme'], ContextProbeNode::$seen[$id]->executionContext, $id);
            $this->assertSame(['automazione_id' => 7], ContextProbeNode::$seen[$id]->metadata, $id);
        }
    }

    public function test_sync_run_captures_context_and_exposes_it_to_nodes(): void
    {
        RecordingContextResolver::$captured = ['tenant' => 'acme'];

        $result = $this->app->make(FlowEngine::class)->runGraph(
            $this->graph(),
            ['persona_id' => 5],
            FlowExecutionOptions::make(metadata: ['automazione_id' => 7]),
        );

        $this->assertSame(['tenant' => 'acme'], FlowRunRecord::query()->findOrFail($result->runId)->execution_context);
        $this->assertSame(['tenant' => 'acme'], ContextProbeNode::$seen['b']->executionContext);
        $this->assertSame(['persona_id' => 5], ContextProbeNode::$seen['b']->runInput);
        $this->assertSame(['automazione_id' => 7], ContextProbeNode::$seen['b']->metadata);
    }

    public function test_timer_sweeper_and_resumed_coordinator_restore_the_run_context(): void
    {
        $this->app['config']->set('laravel-flow.nodes.handlers', [ContextProbeNode::class, TimerNode::class]);
        Carbon::setTestNow('2026-12-12 10:00:00');
        RecordingContextResolver::$captured = ['tenant' => 'acme'];

        $graph = new GraphDefinition(
            [new GraphNode('t', 'test.timer', ['seconds' => 60]), new GraphNode('b', 'test.context_probe')],
            [new Connection('t', 'out', 'b', 'in')],
        );
        $runId = $this->app->make(FlowEngine::class)->dispatchGraph($graph, [], FlowExecutionOptions::make(metadata: ['automazione_id' => 7]));

        // The sweeper runs from the console, where the host context is NOT active.
        RecordingContextResolver::$captured = [];
        RecordingContextResolver::$restored = [];
        Carbon::setTestNow('2026-12-12 10:01:01');
        $this->artisan('flow:resume-due-timers')->assertExitCode(0);
        Carbon::setTestNow();

        $this->assertSame(RunState::Succeeded->value, FlowRunRecord::query()->findOrFail($runId)->status);
        $this->assertNotSame([], RecordingContextResolver::$restored);
        $this->assertSame([['tenant' => 'acme']], array_values(array_unique(RecordingContextResolver::$restored, SORT_REGULAR)));
        $this->assertSame(['automazione_id' => 7], ContextProbeNode::$seen['b']->metadata);
    }

    public function test_null_resolver_is_the_default(): void
    {
        $this->app['config']->set('laravel-flow.context_resolver', null);
        $this->app->forgetInstance(ExecutionContextResolver::class);

        $resolver = $this->app->make(ExecutionContextResolver::class);

        $this->assertInstanceOf(NullContextResolver::class, $resolver);
        $this->assertSame([], $resolver->capture());
        $this->assertSame('ran', $resolver->restore(['x' => 1], static fn (): string => 'ran'));
        $config = require __DIR__.'/../../../config/laravel-flow.php';
        $this->assertSame(NullContextResolver::class, $config['context_resolver']);
    }

    private function drainFakeQueue(): void
    {
        /** @var QueueFake $fake */
        $fake = Queue::getFacadeRoot();
        /** @var array<int, true> $handled */
        $handled = [];

        for ($guard = 0; $guard < 50; $guard++) {
            $pending = [];
            foreach ($fake->pushedJobs() as $jobs) {
                foreach ($jobs as $entry) {
                    if (! isset($handled[spl_object_id($entry['job'])])) {
                        $pending[] = $entry['job'];
                    }
                }
            }

            if ($pending === []) {
                return;
            }

            foreach ($pending as $job) {
                $handled[spl_object_id($job)] = true;
                $this->app->call([$job, 'handle']);
            }
        }

        $this->fail('queue did not drain');
    }
}
