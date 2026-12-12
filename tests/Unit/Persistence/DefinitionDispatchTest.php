<?php

declare(strict_types=1);

namespace Padosoft\LaravelFlow\Tests\Unit\Persistence;

use Illuminate\Support\Facades\Queue;
use Padosoft\LaravelFlow\Contracts\DefinitionRepository;
use Padosoft\LaravelFlow\Executor\Jobs\CoordinatorJob;
use Padosoft\LaravelFlow\Executor\Jobs\NodeJob;
use Padosoft\LaravelFlow\Executor\State\RunState;
use Padosoft\LaravelFlow\FlowEngine;
use Padosoft\LaravelFlow\FlowExecutionOptions;
use Padosoft\LaravelFlow\Graph\Exceptions\DefinitionLifecycleException;
use Padosoft\LaravelFlow\Graph\Exceptions\DefinitionNotFoundException;
use Padosoft\LaravelFlow\Graph\GraphDefinition;
use Padosoft\LaravelFlow\Graph\GraphNode;
use Padosoft\LaravelFlow\Graph\StoredDefinition;
use Padosoft\LaravelFlow\Models\FlowRunRecord;
use Padosoft\LaravelFlow\Tests\Fixtures\GraphNodes\PassThroughNode;
use Padosoft\LaravelFlow\Tests\Fixtures\GraphNodes\QueuedOnOwnQueueNode;

final class DefinitionDispatchTest extends PersistenceTestCase
{
    protected function defineEnvironment($app): void
    {
        parent::defineEnvironment($app);
        $app['config']->set('queue.default', 'sync');
        $app['config']->set('laravel-flow.persistence.enabled', true);
        $app['config']->set('laravel-flow.nodes.handlers', [PassThroughNode::class, QueuedOnOwnQueueNode::class]);
    }

    protected function setUp(): void
    {
        parent::setUp();
        $this->migrateFlowTables();
    }

    private function engine(): FlowEngine
    {
        return $this->app->make(FlowEngine::class);
    }

    private function repository(): DefinitionRepository
    {
        return $this->app->make(DefinitionRepository::class);
    }

    private function graph(string $marker): GraphDefinition
    {
        return new GraphDefinition([new GraphNode('a', 'test.pass', ['in' => ['v' => $marker]])], []);
    }

    /**
     * v1 published, v2 draft.
     *
     * @return array{0: StoredDefinition, 1: StoredDefinition}
     */
    private function publishedThenDraft(string $name = 'automazione-1'): array
    {
        $v1 = $this->repository()->createDraft($name, $this->graph('v1'));
        $v1 = $this->repository()->publish($name, $v1->version);
        $v2 = $this->repository()->createDraft($name, $this->graph('v2'));

        return [$v1, $v2];
    }

    public function test_dispatch_by_name_uses_latest_published_version(): void
    {
        [$v1] = $this->publishedThenDraft();

        $runId = $this->engine()->dispatchDefinition('automazione-1', null, []);

        $run = FlowRunRecord::query()->findOrFail($runId);
        $this->assertSame('automazione-1', $run->definition_name);
        $this->assertSame(1, $run->definition_version);
        $this->assertSame($v1->checksum, $run->definition_checksum);
        $this->assertSame(RunState::Succeeded->value, $run->status);
        $this->assertSame(['v' => 'v1'], $run->output['a']['out'] ?? null);
    }

    public function test_dispatch_by_row_id_resolves_the_name(): void
    {
        [, $v2] = $this->publishedThenDraft();

        // the id of ANY row of the definition identifies it; version null = latest published
        $runId = $this->engine()->dispatchDefinition($v2->id, null, []);

        $run = FlowRunRecord::query()->findOrFail($runId);
        $this->assertSame('automazione-1', $run->definition_name);
        $this->assertSame(1, $run->definition_version);
    }

    public function test_explicit_published_version_is_used(): void
    {
        $this->publishedThenDraft();

        $result = $this->engine()->runDefinition('automazione-1', 1, []);

        $this->assertSame(1, FlowRunRecord::query()->findOrFail($result->runId)->definition_version);
    }

    public function test_explicit_draft_version_is_refused(): void
    {
        $this->publishedThenDraft();

        $this->expectException(DefinitionLifecycleException::class);

        $this->engine()->dispatchDefinition('automazione-1', 2, []);
    }

    public function test_unknown_definition_throws_not_found(): void
    {
        $this->expectException(DefinitionNotFoundException::class);

        $this->engine()->dispatchDefinition('nope', null, []);
    }

    public function test_unknown_row_id_throws_not_found(): void
    {
        $this->expectException(DefinitionNotFoundException::class);

        $this->engine()->runDefinition(999, null, []);
    }

    public function test_definition_without_published_version_throws_not_found(): void
    {
        $this->repository()->createDraft('only-draft', $this->graph('d'));

        $this->expectException(DefinitionNotFoundException::class);

        $this->engine()->runDefinition('only-draft', null, []);
    }

    public function test_run_definition_is_synchronous_and_returns_graph_result(): void
    {
        $this->publishedThenDraft();

        $result = $this->engine()->runDefinition('automazione-1', null, [], FlowExecutionOptions::make(metadata: ['automazione_id' => 1]));

        $this->assertSame(RunState::Succeeded, $result->state);
        $run = FlowRunRecord::query()->findOrFail($result->runId);
        $this->assertSame(1, $run->definition_version);
        $this->assertSame(['automazione_id' => 1], $run->metadata);
    }

    public function test_dry_run_definition_writes_no_rows(): void
    {
        $this->publishedThenDraft();

        $result = $this->engine()->dryRunDefinition('automazione-1', null, []);

        $this->assertSame(RunState::Succeeded, $result->state);
        $this->assertSame(0, FlowRunRecord::query()->count());
    }

    public function test_dispatch_uses_queue_from_options(): void
    {
        $this->publishedThenDraft();
        Queue::fake();

        $this->engine()->dispatchDefinition('automazione-1', null, [], FlowExecutionOptions::make(queue: 'automazioni-azioni'));

        Queue::assertPushedOn('automazioni-azioni', CoordinatorJob::class);
    }

    public function test_node_declaring_a_queue_gets_its_job_on_that_queue(): void
    {
        $name = 'with-ai';
        $draft = $this->repository()->createDraft($name, new GraphDefinition([new GraphNode('ai', 'test.own_queue')], []));
        $this->repository()->publish($name, $draft->version);
        Queue::fake();

        $this->engine()->dispatchDefinition($name, null, [], FlowExecutionOptions::make(queue: 'automazioni-azioni'));

        $coordinator = Queue::pushed(CoordinatorJob::class)->first();
        $this->app->call([$coordinator, 'handle']);

        Queue::assertPushedOn('automazioni-ai', NodeJob::class);
        // the coordinator re-dispatched by the node job stays on the run queue
        $node = Queue::pushed(NodeJob::class)->first();
        $this->app->call([$node, 'handle']);
        Queue::assertPushedOn('automazioni-azioni', CoordinatorJob::class, static fn (CoordinatorJob $job): bool => $job !== $coordinator);
    }

    public function test_node_with_own_queue_sends_the_coordinator_back_to_the_default_queue(): void
    {
        $name = 'with-ai-default';
        $draft = $this->repository()->createDraft($name, new GraphDefinition([new GraphNode('ai', 'test.own_queue')], []));
        $this->repository()->publish($name, $draft->version);
        Queue::fake();

        $this->engine()->dispatchDefinition($name, null, []);

        $coordinator = Queue::pushed(CoordinatorJob::class)->first();
        $this->app->call([$coordinator, 'handle']);
        $node = Queue::pushed(NodeJob::class)->first();
        $this->assertSame('automazioni-ai', $node->queue);
        $this->app->call([$node, 'handle']);

        $followUp = Queue::pushed(CoordinatorJob::class, static fn (CoordinatorJob $job): bool => $job !== $coordinator)->first();
        $this->assertNotNull($followUp);
        $this->assertNull($followUp->queue);
    }
}
