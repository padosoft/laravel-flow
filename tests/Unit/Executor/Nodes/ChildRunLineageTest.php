<?php

declare(strict_types=1);

namespace Padosoft\LaravelFlow\Tests\Unit\Executor\Nodes;

use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Padosoft\LaravelFlow\Contracts\DefinitionRepository;
use Padosoft\LaravelFlow\FlowEngine;
use Padosoft\LaravelFlow\FlowExecutionOptions;
use Padosoft\LaravelFlow\Graph\GraphDefinition;
use Padosoft\LaravelFlow\Graph\GraphNode;
use Padosoft\LaravelFlow\Node\NodeContext;
use Padosoft\LaravelFlow\Tests\Fixtures\GraphNodes\RetryProbeNode;
use Padosoft\LaravelFlow\Tests\Unit\Persistence\PersistenceTestCase;

/**
 * Child runs spawned by foreach/map/subflow inherit the parent's metadata,
 * queue and limits, and get a root derived from the parent's root + node +
 * item index: a retry that respawns them hands every child node the same
 * idempotency key, so a side effect done before the failure is not repeated.
 */
final class ChildRunLineageTest extends PersistenceTestCase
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
        $app['config']->set('laravel-flow.nodes.handlers', [RetryProbeNode::class]);
    }

    protected function setUp(): void
    {
        parent::setUp();
        $this->migrateFlowTables();
        RetryProbeNode::reset();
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
        $repository = $this->app->make(DefinitionRepository::class);
        $repository->publish('child', $repository->createDraft('child', new GraphDefinition([new GraphNode('p', 'test.retry_probe')], []))->version);
        $repository->publish('parent', $repository->createDraft('parent', new GraphDefinition([
            new GraphNode('fe', 'flow.foreach', ['flow' => 'child', 'maxConcurrency' => 2, 'items' => [1, 2]]),
        ], []))->version);
    }

    protected function tearDown(): void
    {
        Schema::dropIfExists('jobs');
        parent::tearDown();
    }

    private function drainQueue(): void
    {
        for ($i = 0; $i < 200 && DB::table('jobs')->count() > 0; $i++) {
            Artisan::call('queue:work', ['connection' => 'database', '--once' => true, '--queue' => 'default']);
        }
    }

    /**
     * @return array<int, string> child item value => idempotency key, for the given attempt
     */
    private function keysByValue(int $attempt): array
    {
        $keys = [];
        $seen = [];

        foreach (RetryProbeNode::$contexts['p'] ?? [] as $context) {
            /** @var NodeContext $context */
            $value = (int) ($context->runInput['value'] ?? 0);
            $seen[$value] = ($seen[$value] ?? 0) + 1;

            if ($seen[$value] === $attempt) {
                $keys[$value] = $context->idempotencyKey;
            }
        }

        ksort($keys);

        return $keys;
    }

    public function test_children_inherit_metadata_and_keep_their_keys_across_a_retry(): void
    {
        RetryProbeNode::$failOnValue = 2;
        $engine = $this->app->make(FlowEngine::class);
        $source = $engine->dispatchDefinition('parent', null, [], FlowExecutionOptions::make(metadata: ['automazione_id' => 4]));
        $this->drainQueue();
        $this->assertNotSame('succeeded', DB::table('flow_runs')->where('id', $source)->value('status'));

        $children = DB::table('flow_runs')->where('definition_name', 'child')->get();
        $this->assertCount(2, $children);
        foreach ($children as $child) {
            $this->assertSame(['automazione_id' => 4], json_decode((string) $child->metadata, true));
            $this->assertNotSame($child->id, $child->root_run_id, 'a child root derives from the parent root');
        }

        RetryProbeNode::$failOnValue = null;
        $retry = $engine->retryRun($source);
        $this->drainQueue();

        $this->assertSame('succeeded', DB::table('flow_runs')->where('id', $retry)->value('status'));
        $first = $this->keysByValue(1);
        $second = $this->keysByValue(2);
        $this->assertCount(2, $first);
        $this->assertSame($first, $second, 'the respawned children get the same idempotency keys');
        $this->assertNotSame($first[1], $first[2]);
    }
}
