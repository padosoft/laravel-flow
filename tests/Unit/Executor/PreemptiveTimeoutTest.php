<?php

declare(strict_types=1);

namespace Padosoft\LaravelFlow\Tests\Unit\Executor;

use Illuminate\Support\Facades\DB;
use Padosoft\LaravelFlow\Executor\NodeExecutor;
use Padosoft\LaravelFlow\Executor\NodeTimeoutException;
use Padosoft\LaravelFlow\Executor\State\NodeState;
use Padosoft\LaravelFlow\Executor\State\RunState;
use Padosoft\LaravelFlow\FlowEngine;
use Padosoft\LaravelFlow\Graph\Connection;
use Padosoft\LaravelFlow\Graph\GraphDefinition;
use Padosoft\LaravelFlow\Graph\GraphNode;
use Padosoft\LaravelFlow\Tests\Fixtures\GraphNodes\PlainSleepingNode;
use Padosoft\LaravelFlow\Tests\Fixtures\GraphNodes\QueueProbeNode;
use Padosoft\LaravelFlow\Tests\Fixtures\GraphNodes\SleepingNode;
use Padosoft\LaravelFlow\Tests\Unit\Persistence\PersistenceTestCase;

final class PreemptiveTimeoutTest extends PersistenceTestCase
{
    protected function defineEnvironment($app): void
    {
        parent::defineEnvironment($app);
        $app['config']->set('queue.default', 'sync');
        $app['config']->set('laravel-flow.persistence.enabled', true);
        $app['config']->set('laravel-flow.nodes.handlers', [SleepingNode::class, QueueProbeNode::class, PlainSleepingNode::class]);
    }

    protected function setUp(): void
    {
        parent::setUp();
        $this->migrateFlowTables();
        SleepingNode::$sleepMicros = 5_000_000;
        SleepingNode::$timeout = 1;
        SleepingNode::$finished = false;
        QueueProbeNode::reset();
    }

    private function engine(): FlowEngine
    {
        return $this->app->make(FlowEngine::class);
    }

    /** s (sleep) -> p (probe) */
    private function graph(): GraphDefinition
    {
        return new GraphDefinition(
            [new GraphNode('s', 'test.sleep'), new GraphNode('p', 'test.probe')],
            [new Connection('s', 'out', 'p', 'in')],
        );
    }

    private function nodeRow(string $runId, string $nodeId): object
    {
        $row = DB::table('flow_run_nodes')->where('run_id', $runId)->where('node_id', $nodeId)->first();
        $this->assertNotNull($row);

        return $row;
    }

    public function test_queued_node_is_interrupted_and_marked_timed_out(): void
    {
        $this->requiresPcntl();

        $started = hrtime(true);
        $runId = $this->engine()->dispatchGraph($this->graph(), []);
        $elapsedSeconds = (hrtime(true) - $started) / 1e9;

        $row = $this->nodeRow($runId, 's');
        $this->assertSame(NodeState::TimedOut->value, $row->status);
        $this->assertSame(NodeTimeoutException::class, $row->error_class);
        $this->assertFalse(SleepingNode::$finished, 'the handler must have been interrupted');
        $this->assertLessThan(3, $elapsedSeconds);
        $this->assertSame('blocked', $this->nodeRow($runId, 'p')->status);
        $this->assertSame(0, QueueProbeNode::count('p'));
    }

    public function test_config_timeout_without_declares_timeout_stays_cooperative_as_in_2x(): void
    {
        $this->app['config']->set('laravel-flow.executor.node_timeout_seconds', 1);
        $this->app->forgetInstance(NodeExecutor::class);
        PlainSleepingNode::$finished = false;

        $runId = $this->engine()->dispatchGraph(new GraphDefinition([new GraphNode('s', 'test.plain_sleep')], []), []);

        $this->assertTrue(PlainSleepingNode::$finished, 'only a node that declares its timeout is interrupted');
        $this->assertSame(NodeState::TimedOut->value, $this->nodeRow($runId, 's')->status);
    }

    public function test_cooperative_timeout_without_pcntl_marks_timed_out(): void
    {
        $this->app['config']->set('laravel-flow.executor.preemptive_timeout', false);
        SleepingNode::$sleepMicros = 1_200_000;

        $runId = $this->engine()->dispatchGraph($this->graph(), []);

        $this->assertTrue(SleepingNode::$finished, 'cooperative mode lets the handler finish');
        $this->assertSame(NodeState::TimedOut->value, $this->nodeRow($runId, 's')->status);
    }

    public function test_sync_run_uses_the_cooperative_check(): void
    {
        SleepingNode::$sleepMicros = 1_200_000;

        $result = $this->engine()->runGraph($this->graph(), []);

        $this->assertTrue(SleepingNode::$finished);
        $this->assertSame(NodeState::TimedOut, $result->nodeStates['s']);
    }

    public function test_preemptive_timeout_restores_previous_alarm_and_handler(): void
    {
        $this->requiresPcntl();
        SleepingNode::$sleepMicros = 50_000;
        SleepingNode::$timeout = 1;

        $sentinel = static function (): void {};
        pcntl_signal(SIGALRM, $sentinel);
        pcntl_alarm(100);

        try {
            $runId = $this->engine()->dispatchGraph($this->graph(), []);

            $this->assertSame(NodeState::Succeeded->value, $this->nodeRow($runId, 's')->status);
            $this->assertSame($sentinel, pcntl_signal_get_handler(SIGALRM));
            $this->assertGreaterThan(90, pcntl_alarm(0));
        } finally {
            pcntl_alarm(0);
            pcntl_signal(SIGALRM, SIG_DFL);
        }
    }

    public function test_an_earlier_worker_deadline_calls_the_worker_handler_and_is_not_rearmed(): void
    {
        $this->requiresPcntl();
        SleepingNode::$sleepMicros = 1_300_000;
        SleepingNode::$timeout = 5;
        $calls = 0;
        pcntl_async_signals(true);
        pcntl_signal(SIGALRM, static function () use (&$calls): void {
            $calls++;
        });
        pcntl_alarm(1);

        try {
            $runId = $this->engine()->dispatchGraph($this->graph(), []);

            $this->assertSame(1, $calls, 'the worker handler runs when its own deadline comes first');
            $this->assertSame(NodeState::Succeeded->value, $this->nodeRow($runId, 's')->status);
            $this->assertSame(0, pcntl_alarm(0), 'a worker alarm that already fired is not armed again');
        } finally {
            pcntl_alarm(0);
            pcntl_signal(SIGALRM, SIG_DFL);
        }
    }

    public function test_timed_out_rolls_up_to_failed_run(): void
    {
        SleepingNode::$sleepMicros = 1_200_000;

        $result = $this->engine()->runGraph(
            new GraphDefinition([new GraphNode('s', 'test.sleep')], []),
            [],
        );

        $this->assertSame(RunState::Failed, $result->state);
        $this->assertSame('failed', DB::table('flow_runs')->where('id', $result->runId)->value('status'));
    }

    public function test_timeout_exception_carries_seconds(): void
    {
        $e = new NodeTimeoutException(7);

        $this->assertSame(7, $e->seconds);
        $this->assertStringContainsString('7', $e->getMessage());
    }

    public function test_timed_out_state_transitions(): void
    {
        $this->assertTrue(NodeState::TimedOut->isTerminal());
        $this->assertTrue(NodeState::Running->canTransitionTo(NodeState::TimedOut));
        $this->assertTrue(NodeState::TimedOut->canTransitionTo(NodeState::Running));
        $this->assertFalse(NodeState::TimedOut->canTransitionTo(NodeState::Succeeded));
    }

    private function requiresPcntl(): void
    {
        if (! function_exists('pcntl_alarm')) {
            $this->markTestSkipped('pcntl is not available.');
        }
    }
}
