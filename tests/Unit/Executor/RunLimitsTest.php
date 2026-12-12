<?php

declare(strict_types=1);

namespace Padosoft\LaravelFlow\Tests\Unit\Executor;

use Illuminate\Support\Facades\DB;
use Padosoft\LaravelFlow\Contracts\DefinitionRepository;
use Padosoft\LaravelFlow\Exceptions\FlowExecutionException;
use Padosoft\LaravelFlow\Exceptions\FlowLimitExceededException;
use Padosoft\LaravelFlow\Executor\State\NodeState;
use Padosoft\LaravelFlow\Executor\State\RunState;
use Padosoft\LaravelFlow\FlowEngine;
use Padosoft\LaravelFlow\FlowExecutionOptions;
use Padosoft\LaravelFlow\Graph\Connection;
use Padosoft\LaravelFlow\Graph\GraphDefinition;
use Padosoft\LaravelFlow\Graph\GraphNode;
use Padosoft\LaravelFlow\Tests\Fixtures\GraphNodes\DoubleNode;
use Padosoft\LaravelFlow\Tests\Fixtures\GraphNodes\QueueProbeNode;
use Padosoft\LaravelFlow\Tests\Unit\Persistence\PersistenceTestCase;

final class RunLimitsTest extends PersistenceTestCase
{
    protected function defineEnvironment($app): void
    {
        parent::defineEnvironment($app);
        $app['config']->set('queue.default', 'sync');
        $app['config']->set('laravel-flow.persistence.enabled', true);
        $app['config']->set('laravel-flow.nodes.handlers', [QueueProbeNode::class, DoubleNode::class]);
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

    /** n1 -> n2 -> n3 -> n4 -> n5 */
    private function chain(): GraphDefinition
    {
        $nodes = [];
        $wires = [];
        for ($i = 1; $i <= 5; $i++) {
            $nodes[] = new GraphNode("n{$i}", 'test.probe');
            if ($i > 1) {
                $wires[] = new Connection('n'.($i - 1), 'out', "n{$i}", 'in');
            }
        }

        return new GraphDefinition($nodes, $wires);
    }

    public function test_sync_run_stops_after_max_steps(): void
    {
        $result = $this->engine()->runGraph($this->chain(), [], FlowExecutionOptions::make(maxSteps: 3));

        $this->assertSame(RunState::Failed, $result->state);
        $this->assertSame(1, QueueProbeNode::count('n3'));
        $this->assertSame(0, QueueProbeNode::count('n4'));
        $this->assertSame(0, QueueProbeNode::count('n5'));
        $this->assertSame(NodeState::Succeeded, $result->nodeStates['n3']);
        $this->assertSame(NodeState::Failed, $result->nodeStates['n4']);
        $this->assertSame(NodeState::Blocked, $result->nodeStates['n5']);
        $this->assertStringContainsString('max_steps', $result->errors['n4']);
        $row = DB::table('flow_run_nodes')->where('run_id', $result->runId)->where('node_id', 'n4')->first();
        $this->assertSame(FlowLimitExceededException::class, $row->error_class);
        $this->assertSame('failed', DB::table('flow_runs')->where('id', $result->runId)->value('status'));
    }

    public function test_queued_run_stops_after_max_steps(): void
    {
        $runId = $this->engine()->dispatchGraph($this->chain(), [], FlowExecutionOptions::make(maxSteps: 3));

        $this->assertSame('failed', DB::table('flow_runs')->where('id', $runId)->value('status'));
        $this->assertSame(1, QueueProbeNode::count('n3'));
        $this->assertSame(0, QueueProbeNode::count('n4'));
        $status = static fn (string $id): string => (string) DB::table('flow_run_nodes')->where('run_id', $runId)->where('node_id', $id)->value('status');
        $this->assertSame('succeeded', $status('n3'));
        $this->assertSame('failed', $status('n4'));
        $this->assertSame('blocked', $status('n5'));
        $this->assertStringContainsString('max_steps', (string) DB::table('flow_run_nodes')->where('run_id', $runId)->where('node_id', 'n4')->value('error_message'));
    }

    public function test_queued_limit_is_read_from_the_run_row(): void
    {
        // the persisted limit wins over anything in memory: tighten it after start
        $runId = $this->engine()->dispatchGraph(new GraphDefinition([new GraphNode('x', 'test.probe')], []), [], FlowExecutionOptions::make(maxSteps: 1));

        $this->assertSame(['max_steps' => 1, 'max_fan_out' => null], json_decode((string) DB::table('flow_runs')->where('id', $runId)->value('limits'), true));
        $this->assertSame('succeeded', DB::table('flow_runs')->where('id', $runId)->value('status'));
    }

    public function test_foreach_over_max_fan_out_fails_without_children(): void
    {
        $repository = $this->app->make(DefinitionRepository::class);
        $stored = $repository->createDraft('doubler', new GraphDefinition([new GraphNode('d', 'test.double')], []));
        $repository->publish('doubler', $stored->version);
        DoubleNode::$invocations = 0;

        $graph = new GraphDefinition([new GraphNode('fe', 'flow.foreach', ['flow' => 'doubler', 'items' => range(1, 11)])], []);

        $result = $this->engine()->runGraph($graph, [], FlowExecutionOptions::make(maxFanOut: 10));

        $this->assertSame(NodeState::Failed, $result->nodeStates['fe']);
        $this->assertStringContainsString('max_fan_out', $result->errors['fe']);
        $this->assertSame(0, DB::table('flow_node_children')->count());
        $this->assertSame(0, DoubleNode::$invocations);

        $runId = $this->engine()->dispatchGraph($graph, [], FlowExecutionOptions::make(maxFanOut: 10));
        $this->assertSame('failed', DB::table('flow_run_nodes')->where('run_id', $runId)->where('node_id', 'fe')->value('status'));
        $this->assertSame(0, DB::table('flow_node_children')->count());
    }

    public function test_config_default_applies_when_options_are_silent(): void
    {
        $this->app['config']->set('laravel-flow.limits.max_steps', 2);

        $result = $this->engine()->runGraph($this->chain(), []);
        $this->assertSame(RunState::Failed, $result->state);
        $this->assertSame(0, QueueProbeNode::count('n3'));

        QueueProbeNode::reset();
        $runId = $this->engine()->dispatchGraph($this->chain(), []);
        $this->assertSame('failed', DB::table('flow_runs')->where('id', $runId)->value('status'));
        $this->assertSame(['max_steps' => 2, 'max_fan_out' => null], json_decode((string) DB::table('flow_runs')->where('id', $runId)->value('limits'), true));

        // explicit options win over config
        QueueProbeNode::reset();
        $this->assertSame(RunState::Succeeded, $this->engine()->runGraph($this->chain(), [], FlowExecutionOptions::make(maxSteps: 10))->state);
    }

    public function test_limit_exception_carries_limit_and_max(): void
    {
        $e = new FlowLimitExceededException('max_fan_out', 10);

        $this->assertSame('max_fan_out', $e->limit);
        $this->assertSame(10, $e->max);
        $this->assertInstanceOf(FlowExecutionException::class, $e);
    }
}
