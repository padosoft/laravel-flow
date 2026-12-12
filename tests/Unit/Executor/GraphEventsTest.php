<?php

declare(strict_types=1);

namespace Padosoft\LaravelFlow\Tests\Unit\Executor;

use Illuminate\Support\Facades\Event;
use Padosoft\LaravelFlow\Contracts\RunNodeRepository;
use Padosoft\LaravelFlow\Events\NodeFailed;
use Padosoft\LaravelFlow\Events\NodeSucceeded;
use Padosoft\LaravelFlow\Events\NodeTimedOut;
use Padosoft\LaravelFlow\Events\RunFailed;
use Padosoft\LaravelFlow\Events\RunStarted;
use Padosoft\LaravelFlow\Events\RunSucceeded;
use Padosoft\LaravelFlow\Executor\QueueGraphCoordinator;
use Padosoft\LaravelFlow\FlowEngine;
use Padosoft\LaravelFlow\FlowExecutionOptions;
use Padosoft\LaravelFlow\Graph\Connection;
use Padosoft\LaravelFlow\Graph\GraphDefinition;
use Padosoft\LaravelFlow\Graph\GraphNode;
use Padosoft\LaravelFlow\Tests\Fixtures\GraphNodes\FailingGraphNode;
use Padosoft\LaravelFlow\Tests\Fixtures\GraphNodes\QueueProbeNode;
use Padosoft\LaravelFlow\Tests\Fixtures\GraphNodes\SecretFailingNode;
use Padosoft\LaravelFlow\Tests\Fixtures\GraphNodes\SleepingNode;
use Padosoft\LaravelFlow\Tests\Unit\Persistence\PersistenceTestCase;

final class GraphEventsTest extends PersistenceTestCase
{
    protected function defineEnvironment($app): void
    {
        parent::defineEnvironment($app);
        $app['config']->set('queue.default', 'sync');
        $app['config']->set('laravel-flow.persistence.enabled', true);
        $app['config']->set('laravel-flow.persistence.redaction.enabled', true);
        $app['config']->set('laravel-flow.persistence.redaction.keys', ['token', 'apiKey', 'api-key']);
        $app['config']->set('laravel-flow.nodes.handlers', [QueueProbeNode::class, FailingGraphNode::class, SecretFailingNode::class, SleepingNode::class]);
    }

    protected function setUp(): void
    {
        parent::setUp();
        $this->migrateFlowTables();
        QueueProbeNode::reset();
    }

    private function engine(): FlowEngine
    {
        return $this->app->make(FlowEngine::class);
    }

    private function chain(string $second = 'test.probe'): GraphDefinition
    {
        return new GraphDefinition(
            [new GraphNode('a', 'test.probe'), new GraphNode('b', $second)],
            [new Connection('a', 'out', 'b', 'in')],
        );
    }

    public function test_sync_run_emits_started_node_and_finished_events_with_metadata(): void
    {
        Event::fake([RunStarted::class, RunSucceeded::class, RunFailed::class, NodeSucceeded::class, NodeFailed::class]);

        $result = $this->engine()->runGraph($this->chain(), [], FlowExecutionOptions::make(metadata: ['automazione_id' => 7]), 'automazione-x');

        Event::assertDispatchedTimes(RunStarted::class, 1);
        Event::assertDispatched(RunStarted::class, fn (RunStarted $e): bool => $e->runId === $result->runId
            && $e->definitionName === 'automazione-x' && $e->metadata === ['automazione_id' => 7] && $e->dryRun === false);
        Event::assertDispatchedTimes(NodeSucceeded::class, 2);
        Event::assertDispatched(NodeSucceeded::class, fn (NodeSucceeded $e): bool => $e->nodeId === 'b'
            && $e->nodeType === 'test.probe' && $e->metadata === ['automazione_id' => 7] && $e->attempts === 1 && $e->durationMs !== null);
        Event::assertDispatched(RunSucceeded::class, fn (RunSucceeded $e): bool => $e->metadata === ['automazione_id' => 7]);
        Event::assertNotDispatched(RunFailed::class);
    }

    public function test_failed_node_emits_node_failed_and_run_failed_once(): void
    {
        Event::fake([RunFailed::class, RunSucceeded::class, NodeFailed::class]);

        $result = $this->engine()->runGraph($this->chain('test.fail'), []);

        Event::assertDispatchedTimes(NodeFailed::class, 1);
        Event::assertDispatched(NodeFailed::class, fn (NodeFailed $e): bool => $e->nodeId === 'b'
            && $e->errorClass === \RuntimeException::class && str_contains((string) $e->error, 'on purpose'));
        Event::assertDispatchedTimes(RunFailed::class, 1);
        Event::assertDispatched(RunFailed::class, fn (RunFailed $e): bool => $e->runId === $result->runId
            && $e->failedNodeId === 'b' && str_contains((string) $e->error, 'on purpose'));
        Event::assertNotDispatched(RunSucceeded::class);
    }

    public function test_queued_run_emits_events_once(): void
    {
        Event::fake([RunStarted::class, RunSucceeded::class, NodeSucceeded::class]);

        $this->engine()->dispatchGraph($this->chain(), [], FlowExecutionOptions::make(metadata: ['esecuzione_id' => 3]));

        Event::assertDispatchedTimes(RunStarted::class, 1);
        Event::assertDispatchedTimes(NodeSucceeded::class, 2);
        Event::assertDispatchedTimes(RunSucceeded::class, 1);
        Event::assertDispatched(RunSucceeded::class, fn (RunSucceeded $e): bool => $e->metadata === ['esecuzione_id' => 3]);
    }

    public function test_queued_run_emits_run_succeeded_once_under_coordinator_race(): void
    {
        Event::fake([RunSucceeded::class]);
        $graph = new GraphDefinition([new GraphNode('a', 'test.probe'), new GraphNode('b', 'test.probe')], []);
        $coordinator = $this->app->make(QueueGraphCoordinator::class);
        $runId = $coordinator->start($graph, [], null, 'graph');
        $nodes = $this->app->make(RunNodeRepository::class);
        $nodes->createOrUpdate($runId, 'a', ['node_type' => 'test.probe', 'status' => 'succeeded']);
        $nodes->createOrUpdate($runId, 'b', ['node_type' => 'test.probe', 'status' => 'succeeded']);

        $coordinator->advance($runId, $graph);
        $coordinator->advance($runId, $graph);

        Event::assertDispatchedTimes(RunSucceeded::class, 1);
    }

    public function test_timeout_emits_node_timed_out(): void
    {
        SleepingNode::$sleepMicros = 1_200_000;
        SleepingNode::$timeout = 1;
        Event::fake([NodeTimedOut::class, NodeFailed::class]);

        $this->engine()->runGraph(new GraphDefinition([new GraphNode('s', 'test.sleep')], []), []);

        Event::assertDispatched(NodeTimedOut::class, fn (NodeTimedOut $e): bool => $e->nodeId === 's' && $e->seconds === 1);
        Event::assertNotDispatched(NodeFailed::class);
    }

    public function test_error_message_in_event_is_redacted(): void
    {
        Event::fake([NodeFailed::class, RunFailed::class]);

        $this->engine()->runGraph(new GraphDefinition([new GraphNode('n', 'test.secretfail')], []), []);

        Event::assertDispatched(NodeFailed::class, function (NodeFailed $e): bool {
            $text = (string) $e->error;

            return ! str_contains($text, 'plain-secret') && ! str_contains($text, 'auth-secret') && str_contains($text, '[redacted]');
        });
        Event::assertDispatched(RunFailed::class, fn (RunFailed $e): bool => ! str_contains((string) $e->error, 'plain-secret'));
    }

    public function test_dry_run_emits_run_events_but_no_node_events_for_skipped_nodes(): void
    {
        Event::fake([RunStarted::class, RunSucceeded::class, NodeSucceeded::class, NodeFailed::class]);

        $this->engine()->dryRunGraph(new GraphDefinition([new GraphNode('f', 'test.fail')], []), []);

        Event::assertDispatched(RunStarted::class, fn (RunStarted $e): bool => $e->dryRun === true);
        Event::assertNotDispatched(NodeSucceeded::class);
    }
}
