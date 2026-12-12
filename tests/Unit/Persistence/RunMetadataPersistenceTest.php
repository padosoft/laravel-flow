<?php

declare(strict_types=1);

namespace Padosoft\LaravelFlow\Tests\Unit\Persistence;

use Padosoft\LaravelFlow\FlowEngine;
use Padosoft\LaravelFlow\FlowExecutionOptions;
use Padosoft\LaravelFlow\Graph\GraphDefinition;
use Padosoft\LaravelFlow\Graph\GraphNode;
use Padosoft\LaravelFlow\Models\FlowRunRecord;
use Padosoft\LaravelFlow\Tests\Fixtures\GraphNodes\PassThroughNode;

final class RunMetadataPersistenceTest extends PersistenceTestCase
{
    protected function defineEnvironment($app): void
    {
        parent::defineEnvironment($app);
        $app['config']->set('queue.default', 'sync');
        $app['config']->set('laravel-flow.persistence.enabled', true);
        $app['config']->set('laravel-flow.nodes.handlers', [PassThroughNode::class]);
    }

    protected function setUp(): void
    {
        parent::setUp();
        $this->migrateFlowTables();
    }

    private function graph(): GraphDefinition
    {
        return new GraphDefinition([new GraphNode('a', 'test.pass', ['in' => ['x' => 1]])], []);
    }

    public function test_graph_run_persists_metadata_limits_and_queue(): void
    {
        $result = $this->app->make(FlowEngine::class)->runGraph(
            $this->graph(),
            [],
            FlowExecutionOptions::make(maxSteps: 10, metadata: ['esecuzione_id' => 3], queue: 'q'),
        );

        $run = FlowRunRecord::query()->findOrFail($result->runId);

        $this->assertSame(['esecuzione_id' => 3], $run->metadata);
        $this->assertSame(['max_steps' => 10, 'max_fan_out' => null], $run->limits);
        $this->assertSame('q', $run->queue);
        $this->assertSame($result->runId, $run->root_run_id);
    }

    public function test_queued_graph_run_persists_metadata_limits_and_queue(): void
    {
        $runId = $this->app->make(FlowEngine::class)->dispatchGraph(
            $this->graph(),
            [],
            FlowExecutionOptions::make(maxFanOut: 5, metadata: ['automazione_id' => 7]),
        );

        $run = FlowRunRecord::query()->findOrFail($runId);

        $this->assertSame(['automazione_id' => 7], $run->metadata);
        $this->assertSame(['max_steps' => null, 'max_fan_out' => 5], $run->limits);
        $this->assertSame($runId, $run->root_run_id);
    }

    public function test_run_without_v3_options_stores_nulls(): void
    {
        $result = $this->app->make(FlowEngine::class)->runGraph($this->graph(), []);

        $run = FlowRunRecord::query()->findOrFail($result->runId);

        $this->assertNull($run->metadata);
        $this->assertNull($run->limits);
        $this->assertNull($run->queue);
    }
}
