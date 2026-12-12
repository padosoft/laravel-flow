<?php

declare(strict_types=1);

namespace Padosoft\LaravelFlow\Tests\Unit\Persistence;

use Illuminate\Support\Facades\DB;
use Padosoft\LaravelFlow\Contracts\DefinitionRepository;
use Padosoft\LaravelFlow\Exceptions\FlowExecutionException;
use Padosoft\LaravelFlow\FlowEngine;
use Padosoft\LaravelFlow\FlowExecutionOptions;
use Padosoft\LaravelFlow\Graph\Connection;
use Padosoft\LaravelFlow\Graph\GraphDefinition;
use Padosoft\LaravelFlow\Graph\GraphNode;
use Padosoft\LaravelFlow\Models\FlowRunRecord;
use Padosoft\LaravelFlow\Tests\Fixtures\Context\RecordingContextResolver;
use Padosoft\LaravelFlow\Tests\Fixtures\GraphNodes\RetryProbeNode;

final class RetryRunTest extends PersistenceTestCase
{
    protected function defineEnvironment($app): void
    {
        parent::defineEnvironment($app);
        $app['config']->set('queue.default', 'sync');
        $app['config']->set('laravel-flow.persistence.enabled', true);
        $app['config']->set('laravel-flow.nodes.handlers', [RetryProbeNode::class]);
    }

    protected function setUp(): void
    {
        parent::setUp();
        $this->migrateFlowTables();
        RetryProbeNode::reset();
        $repository = $this->app->make(DefinitionRepository::class);
        $draft = $repository->createDraft('catena', new GraphDefinition(
            [new GraphNode('a', 'test.retry_probe'), new GraphNode('b', 'test.retry_probe'), new GraphNode('c', 'test.retry_probe')],
            [new Connection('a', 'out', 'b', 'in'), new Connection('b', 'out', 'c', 'in')],
        ));
        $repository->publish('catena', $draft->version);
    }

    private function engine(): FlowEngine
    {
        return $this->app->make(FlowEngine::class);
    }

    private function nodeStatus(string $runId, string $nodeId): ?string
    {
        $status = DB::table('flow_run_nodes')->where('run_id', $runId)->where('node_id', $nodeId)->value('status');

        return is_string($status) ? $status : null;
    }

    private function failedAtB(): string
    {
        RetryProbeNode::$failOn = ['b'];
        $runId = $this->engine()->dispatchDefinition('catena', null, ['x' => 1], FlowExecutionOptions::make(metadata: ['automazione_id' => 9]));
        RetryProbeNode::$failOn = [];
        $this->assertContains(FlowRunRecord::query()->findOrFail($runId)->status, ['failed', 'partially_succeeded']);

        return $runId;
    }

    public function test_retry_does_not_reexecute_succeeded_nodes(): void
    {
        $source = $this->failedAtB();

        $retry = $this->engine()->retryRun($source);

        $this->assertNotSame($source, $retry);
        $run = FlowRunRecord::query()->findOrFail($retry);
        $this->assertSame('succeeded', $run->status);
        $this->assertSame($source, $run->replayed_from_run_id);
        $this->assertSame($source, $run->root_run_id);
        $this->assertSame(1, $run->definition_version);
        $this->assertSame(['x' => 1], $run->input);
        $this->assertSame(1, RetryProbeNode::$invocations['a'], 'a already succeeded: copied, not re-run');
        $this->assertSame(2, RetryProbeNode::$invocations['b']);
        $this->assertSame(1, RetryProbeNode::$invocations['c']);
        $this->assertSame('succeeded', $this->nodeStatus($retry, 'a'));
        // b received a's copied output
        $this->assertSame(['from' => 'a', 'got' => null], RetryProbeNode::$contexts['b'][1]->inputs['in']);
    }

    public function test_retry_from_node_reruns_it_and_descendants(): void
    {
        $source = $this->engine()->dispatchDefinition('catena', null, []);

        $retry = $this->engine()->retryRun($source, 'b');

        $this->assertSame('succeeded', FlowRunRecord::query()->findOrFail($retry)->status);
        $this->assertSame(['a' => 1, 'b' => 2, 'c' => 2], RetryProbeNode::$invocations);
    }

    public function test_rerun_node_runs_only_that_node_and_skips_descendants(): void
    {
        $source = $this->engine()->dispatchDefinition('catena', null, []);

        $retry = $this->engine()->rerunNode($source, 'b');

        $this->assertSame(['a' => 1, 'b' => 2, 'c' => 1], RetryProbeNode::$invocations);
        $this->assertSame('succeeded', $this->nodeStatus($retry, 'a'));
        $this->assertSame('succeeded', $this->nodeStatus($retry, 'b'));
        $this->assertSame('skipped', $this->nodeStatus($retry, 'c'));
        $this->assertNotSame('failed', FlowRunRecord::query()->findOrFail($retry)->status);
    }

    public function test_idempotency_key_is_stable_across_retries(): void
    {
        $source = $this->failedAtB();
        $retry = $this->engine()->retryRun($source);
        $second = $this->engine()->retryRun($retry, 'b');

        [$first, $again, $third] = RetryProbeNode::$contexts['b'];
        $this->assertSame(hash('sha256', $source.'|b'), $first->idempotencyKey);
        $this->assertSame($first->idempotencyKey, $again->idempotencyKey);
        $this->assertSame($first->idempotencyKey, $third->idempotencyKey);
        $this->assertNotSame($first->idempotencyKey, RetryProbeNode::$contexts['c'][0]->idempotencyKey);
        $this->assertSame($source, FlowRunRecord::query()->findOrFail($second)->root_run_id);
    }

    public function test_retry_restores_source_execution_context(): void
    {
        $this->app['config']->set('laravel-flow.context_resolver', RecordingContextResolver::class);
        RecordingContextResolver::$captured = ['tenant' => 'acme'];
        $source = $this->failedAtB();

        RecordingContextResolver::$captured = ['tenant' => 'other'];
        $retry = $this->engine()->retryRun($source);

        $this->assertSame(['tenant' => 'acme'], FlowRunRecord::query()->findOrFail($retry)->execution_context);
        $this->assertSame(['tenant' => 'acme'], RetryProbeNode::$contexts['b'][1]->executionContext);
    }

    public function test_retry_of_running_run_is_refused(): void
    {
        $source = $this->engine()->dispatchDefinition('catena', null, []);
        DB::table('flow_runs')->where('id', $source)->update(['status' => 'running']);

        $this->expectException(FlowExecutionException::class);
        $this->engine()->retryRun($source);
    }

    public function test_unknown_node_or_unpinned_run_is_refused(): void
    {
        $source = $this->engine()->dispatchDefinition('catena', null, []);

        try {
            $this->engine()->rerunNode($source, 'ghost');
            $this->fail('expected FlowExecutionException for an unknown node');
        } catch (FlowExecutionException) {
        }

        DB::table('flow_runs')->where('id', $source)->update(['definition_version' => null]);
        $this->expectException(FlowExecutionException::class);
        $this->engine()->retryRun($source);
    }

    public function test_retry_records_actor_in_metadata_and_audit(): void
    {
        $source = $this->failedAtB();

        $retry = $this->engine()->retryRun($source, 'b', ['user_id' => 5]);

        $metadata = FlowRunRecord::query()->findOrFail($retry)->metadata;
        $this->assertSame(9, $metadata['automazione_id'] ?? null);
        $this->assertSame(['of' => $source, 'from_node' => 'b', 'actor' => ['user_id' => 5]], $metadata['retry'] ?? null);

        $audit = DB::table('flow_audit')->where('run_id', $retry)->where('event', 'retry_requested')->first();
        $this->assertNotNull($audit);
        $this->assertStringContainsString('"user_id":5', (string) $audit->payload);
    }

    public function test_cancel_run_is_an_alias_of_cancel(): void
    {
        $source = $this->engine()->dispatchDefinition('catena', null, []);

        $this->assertSame($this->engine()->cancel($source)->status, $this->engine()->cancelRun($source, ['user_id' => 1])->status);

        DB::table('flow_runs')->where('id', $source)->update(['status' => 'running', 'finished_at' => null]);
        $this->assertSame('aborted', $this->engine()->cancelRun($source)->status);
    }
}
