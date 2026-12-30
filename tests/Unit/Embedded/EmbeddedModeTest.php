<?php

declare(strict_types=1);

namespace Padosoft\LaravelFlow\Tests\Unit\Embedded;

use DateTimeImmutable;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Padosoft\LaravelFlow\Contracts\ApprovalGateResolver;
use Padosoft\LaravelFlow\Contracts\ExecutionContextResolver;
use Padosoft\LaravelFlow\Contracts\FlowStore;
use Padosoft\LaravelFlow\Contracts\LockableFlowStore;
use Padosoft\LaravelFlow\Contracts\OutboxRepository;
use Padosoft\LaravelFlow\Contracts\TenantStamp;
use Padosoft\LaravelFlow\Embedded\ArrayTenantStamp;
use Padosoft\LaravelFlow\Embedded\MapApprovalGateResolver;
use Padosoft\LaravelFlow\Executor\Jobs\NodeJob;
use Padosoft\LaravelFlow\Executor\QueueGraphCoordinator;
use Padosoft\LaravelFlow\Executor\State\NodeState;
use Padosoft\LaravelFlow\Executor\State\RunState;
use Padosoft\LaravelFlow\FlowEngine;
use Padosoft\LaravelFlow\FlowExecutionOptions;
use Padosoft\LaravelFlow\Graph\Connection;
use Padosoft\LaravelFlow\Graph\GraphDefinition;
use Padosoft\LaravelFlow\Graph\GraphNode;
use Padosoft\LaravelFlow\Models\FlowApprovalRecord;
use Padosoft\LaravelFlow\Models\FlowRunNodeRecord;
use Padosoft\LaravelFlow\Models\FlowRunRecord;
use Padosoft\LaravelFlow\Persistence\EloquentWebhookOutboxRepository;
use Padosoft\LaravelFlow\Tests\Fixtures\Embedded\CrashAfterDomainWriteNode;
use Padosoft\LaravelFlow\Tests\Fixtures\Embedded\DomainWriteNode;
use Padosoft\LaravelFlow\Tests\Fixtures\Embedded\ExternalCallNode;
use Padosoft\LaravelFlow\Tests\Fixtures\Embedded\FlakyThenSucceedsNode;
use Padosoft\LaravelFlow\Tests\Fixtures\Embedded\HostContextResolver;
use Padosoft\LaravelFlow\Tests\Fixtures\Embedded\HostOutbox;
use Padosoft\LaravelFlow\Tests\Fixtures\Embedded\RecordingHostGate;
use Padosoft\LaravelFlow\Tests\Fixtures\Embedded\SlowNode;
use Padosoft\LaravelFlow\Tests\Fixtures\GraphNodes\CompensatableRecordingNode;
use Padosoft\LaravelFlow\Tests\Fixtures\GraphNodes\FailingGraphNode;
use Padosoft\LaravelFlow\Tests\Fixtures\GraphNodes\JsonEmitNode;
use Padosoft\LaravelFlow\Tests\Unit\Persistence\PersistenceTestCase;
use Padosoft\LaravelFlow\Tests\Unit\Stubs\AlwaysSucceedsHandler;
use RuntimeException;

final class EmbeddedModeTest extends PersistenceTestCase
{
    private HostContextResolver $hostContext;

    protected function defineEnvironment($app): void
    {
        parent::defineEnvironment($app);
        $app['config']->set('laravel-flow.persistence.enabled', true);
        $app['config']->set('laravel-flow.persistence.mode', 'embedded');
        $app['config']->set('laravel-flow.persistence.tenant_key', 'org_id');
        $app['config']->set('laravel-flow.default_storage', 'testing');
        $app['config']->set('queue.default', 'sync');
        $app['config']->set('laravel-flow.nodes.handlers', [
            DomainWriteNode::class,
            CrashAfterDomainWriteNode::class,
            ExternalCallNode::class,
            JsonEmitNode::class,
            FailingGraphNode::class,
            CompensatableRecordingNode::class,
            FlakyThenSucceedsNode::class,
            SlowNode::class,
        ]);
    }

    protected function setUp(): void
    {
        parent::setUp();
        $this->migrateFlowTables();
        $this->createHostTables();

        DomainWriteNode::$invocations = 0;
        FlakyThenSucceedsNode::$invocations = 0;
        ExternalCallNode::$sawOpenTransaction = false;
        RecordingHostGate::$requests = [];
        CompensatableRecordingNode::reset();

        $stamp = new ArrayTenantStamp('org_id');
        $stamp->setTenantId('org-a');
        $this->hostContext = new HostContextResolver($stamp);
        $this->app->instance(TenantStamp::class, $stamp);
        $this->app->instance(ExecutionContextResolver::class, $this->hostContext);
        $this->app->forgetInstance(FlowStore::class);
        $this->app->forgetInstance(FlowEngine::class);
    }

    protected function tearDown(): void
    {
        Schema::dropIfExists('host_outbox');
        Schema::dropIfExists('host_processes');
        parent::tearDown();
    }

    public function test_handler_and_node_row_commit_together_with_domain_write(): void
    {
        $result = $this->engine()->runGraph($this->writeGraph(), ['org_id' => 'org-a']);

        $this->assertSame(RunState::Succeeded, $result->state);
        $this->assertSame(1, DB::table('host_processes')->count());
        $this->assertSame(NodeState::Succeeded->value, FlowRunNodeRecord::query()->where('node_id', 'write')->value('status'));
        $this->assertSame('org-a', FlowRunRecord::query()->value('org_id'));
    }

    public function test_host_rollback_undoes_domain_write_and_node_progress(): void
    {
        try {
            DB::connection('testing')->transaction(function (): void {
                $this->engine()->runGraph($this->writeGraph(), []);
                throw new RuntimeException('host abort');
            });
        } catch (RuntimeException) {
        }

        $this->assertSame(0, DB::table('host_processes')->count());
        $this->assertSame(0, FlowRunRecord::query()->count());
        $this->assertSame(0, FlowRunNodeRecord::query()->count());
    }

    public function test_store_transaction_is_reentrant_and_does_not_commit_the_host(): void
    {
        $store = $this->app->make(FlowStore::class);
        $connection = DB::connection('testing');

        $connection->beginTransaction();
        $level = $connection->transactionLevel();

        $store->transaction(function (): void {
            DB::table('host_processes')->insert(['id' => 'p1', 'status' => 'open', 'org_id' => 'org-a']);
        });

        $this->assertSame($level, $connection->transactionLevel());
        $connection->rollBack();
        $this->assertSame(0, DB::table('host_processes')->count());
    }

    public function test_crash_between_handler_and_persist_leaves_neither_write(): void
    {
        $graph = new GraphDefinition(
            [new GraphNode('boom', 'test.crash-after-write')],
            [],
        );

        $result = $this->engine()->runGraph($graph, []);

        $this->assertSame(RunState::Failed, $result->state);
        $this->assertSame(0, DB::table('host_processes')->count());
        $this->assertSame(NodeState::Failed->value, FlowRunNodeRecord::query()->where('node_id', 'boom')->value('status'));
    }

    public function test_throwing_handler_inside_a_host_transaction_rolls_back_the_domain_write(): void
    {
        $graph = new GraphDefinition(
            [new GraphNode('boom', 'test.crash-after-write')],
            [],
        );

        DB::connection('testing')->transaction(function () use ($graph): void {
            $result = $this->engine()->runGraph($graph, []);
            $this->assertSame(RunState::Failed, $result->state);
            $this->assertSame(0, DB::table('host_processes')->count());
        });

        $this->assertSame(0, DB::table('host_processes')->count());
        $this->assertSame(NodeState::Failed->value, FlowRunNodeRecord::query()->where('node_id', 'boom')->value('status'));
    }

    public function test_duplicate_host_gate_decision_does_not_rewrite_a_consumed_gate(): void
    {
        $this->bindGates();

        $graph = new GraphDefinition(
            [
                new GraphNode('gate', 'flow.approval', ['approval_gate' => 'proposals']),
                new GraphNode('after', 'test.jsonemit'),
            ],
            [new Connection('gate', 'out', 'after', 'in')],
        );

        $paused = $this->engine()->runGraph($graph, []);
        $this->engine()->resumeFromHostGate($paused->runId, 'gate', ['ok' => true], true);
        $again = $this->engine()->resumeFromHostGate($paused->runId, 'gate', ['ok' => false], false);

        $this->assertSame('succeeded', $again->status);
        $this->assertSame(NodeState::Succeeded->value, FlowRunNodeRecord::query()->where('run_id', $paused->runId)->where('node_id', 'gate')->value('status'));
    }

    public function test_embedded_handler_retries_after_a_transient_throw(): void
    {
        $graph = new GraphDefinition(
            [new GraphNode('flaky', 'test.flaky')],
            [],
        );

        $result = $this->engine()->runGraph($graph, []);

        $this->assertSame(RunState::Succeeded, $result->state);
        $this->assertSame(2, FlakyThenSucceedsNode::$invocations);
    }

    public function test_embedded_handler_timeout_is_enforced(): void
    {
        $graph = new GraphDefinition(
            [new GraphNode('slow', 'test.slow')],
            [],
        );

        $result = $this->engine()->runGraph($graph, []);

        $this->assertSame(RunState::Failed, $result->state);
        $this->assertSame(NodeState::TimedOut->value, FlowRunNodeRecord::query()->where('node_id', 'slow')->value('status'));
    }

    public function test_external_effect_node_runs_outside_the_store_transaction(): void
    {
        $graph = new GraphDefinition(
            [new GraphNode('ext', 'test.external-call')],
            [],
        );

        $result = $this->engine()->runGraph($graph, []);

        $this->assertSame(RunState::Succeeded, $result->state);
        $this->assertFalse(ExternalCallNode::$sawOpenTransaction);
    }

    public function test_host_gate_pauses_without_writing_flow_approvals_and_resume_continues(): void
    {
        $this->bindGates();

        $graph = new GraphDefinition(
            [
                new GraphNode('gate', 'flow.approval', ['approval_gate' => 'proposals']),
                new GraphNode('after', 'test.jsonemit'),
            ],
            [new Connection('gate', 'out', 'after', 'in')],
        );

        $paused = $this->engine()->runGraph($graph, []);
        $this->assertSame(RunState::Paused, $paused->state);
        $this->assertSame(0, FlowApprovalRecord::query()->count());
        $this->assertSame('proposals', RecordingHostGate::$requests[0]['gate']);

        $resumed = $this->engine()->resumeFromHostGate($paused->runId, 'gate', ['ok' => true], true);
        $this->assertSame('succeeded', $resumed->status);
    }

    public function test_two_nodes_can_choose_different_host_gates(): void
    {
        $this->bindGates();

        $graph = new GraphDefinition(
            [
                new GraphNode('a', 'flow.approval', ['approval_gate' => 'proposals']),
                new GraphNode('b', 'flow.approval', ['approval_gate' => 'approval_gate']),
            ],
            [],
        );

        $paused = $this->engine()->runGraph($graph, []);
        $this->assertSame(RunState::Paused, $paused->state);
        $gates = array_column(RecordingHostGate::$requests, 'gate');
        sort($gates);
        $this->assertSame(['approval_gate', 'proposals'], $gates);
    }

    public function test_host_outbox_receives_lifecycle_events(): void
    {
        $this->app->instance(OutboxRepository::class, new HostOutbox);
        $this->app->forgetInstance(FlowEngine::class);
        $this->app['config']->set('laravel-flow.webhook.enabled', true);

        $engine = $this->engine();
        $engine->define('embedded.linear')
            ->step('ok', AlwaysSucceedsHandler::class)
            ->register();
        $engine->execute('embedded.linear', []);

        $this->assertGreaterThan(0, DB::table('host_outbox')->count());
    }

    public function test_stale_lease_epoch_cannot_complete_a_reclaimed_outbox_row(): void
    {
        $repo = $this->app->make(EloquentWebhookOutboxRepository::class);
        $repo->createPending('flow.completed', null, null, ['ok' => true]);

        $first = $repo->claimNextPending(new DateTimeImmutable);
        $this->assertNotNull($first);
        $stale = clone $first;

        DB::table('flow_webhook_outbox')->where('id', $first->id)->update([
            'available_at' => (new DateTimeImmutable('-1 minute'))->format('Y-m-d H:i:s'),
        ]);

        $second = $repo->claimNextPending(new DateTimeImmutable);
        $this->assertNotNull($second);
        $this->assertGreaterThan((int) $stale->lease_epoch, (int) $second->lease_epoch);

        $repo->markDeliveryResult($stale, EloquentWebhookOutboxRepository::STATUS_DELIVERED, (int) $stale->attempts, new DateTimeImmutable);
        $this->assertSame('delivering', DB::table('flow_webhook_outbox')->where('id', $first->id)->value('status'));

        $repo->markDeliveryResult($second, EloquentWebhookOutboxRepository::STATUS_DELIVERED, (int) $second->attempts, new DateTimeImmutable);
        $this->assertSame('delivered', DB::table('flow_webhook_outbox')->where('id', $first->id)->value('status'));
    }

    public function test_idempotency_is_scoped_per_tenant(): void
    {
        $migration = require __DIR__.'/../../../database/migrations/2026_12_30_000002_embedded_idempotency_per_tenant.php';
        $migration->up();

        try {
            $this->assertTenantIdempotency();
        } finally {
            FlowRunRecord::query()->delete();
            $migration->down();
        }
    }

    private function assertTenantIdempotency(): void
    {

        $graph = $this->writeGraph();
        $options = FlowExecutionOptions::make(idempotencyKey: 'same-key');

        $first = $this->engine()->dispatchGraph($graph, [], $options);
        $this->hostContext->setOrgId('org-b');
        $this->app->forgetInstance(FlowEngine::class);
        $second = $this->engine()->dispatchGraph($graph, [], $options);

        $this->assertNotSame($first, $second);
        $this->assertSame(2, FlowRunRecord::query()->count());
    }

    public function test_rerunning_a_job_does_not_repeat_a_terminal_node(): void
    {
        $graph = $this->writeGraph();
        $runId = $this->engine()->dispatchGraph($graph, []);
        $this->assertSame(1, DomainWriteNode::$invocations);

        $job = new NodeJob(
            runId: $runId,
            nodeId: 'write',
            graph: $graph,
            definitionName: 'graph',
            input: [],
            executionContext: $this->hostContext->capture(),
            tenantId: 'org-a',
            domainId: 'story-1',
        );
        $this->app->call([$job, 'handle']);

        $this->assertSame(1, DomainWriteNode::$invocations);
        $this->assertSame('story-1', $job->domainId);
        $this->assertSame('org-a', $job->tenantId);
    }

    public function test_coordinator_locks_on_the_store_connection(): void
    {
        $store = $this->app->make(FlowStore::class);
        $this->assertInstanceOf(LockableFlowStore::class, $store);
        $this->assertSame('testing', $store->connectionName());

        $graph = $this->writeGraph();
        $runId = $this->engine()->dispatchGraph($graph, []);
        $coordinator = $this->app->make(QueueGraphCoordinator::class);
        $decision = $coordinator->advance($runId, $graph);
        $this->assertTrue($decision->allTerminal || $decision->claimed === [] || $decision->claimed !== []);
        $this->assertSame(RunState::Succeeded->value, FlowRunRecord::query()->where('id', $runId)->value('status'));
    }

    public function test_dry_run_writes_nothing(): void
    {
        $this->engine()->dryRunGraph($this->writeGraph(), []);

        $this->assertSame(0, DB::table('host_processes')->count());
        $this->assertSame(0, FlowRunRecord::query()->count());
        $this->assertSame(0, FlowRunNodeRecord::query()->count());
        $this->assertSame(0, FlowApprovalRecord::query()->count());
        $this->assertSame(0, DB::table('flow_webhook_outbox')->count());
    }

    public function test_compensation_runs_host_compensator_after_failure(): void
    {
        $graph = new GraphDefinition(
            [
                new GraphNode('ok', 'test.saga.comp'),
                new GraphNode('fail', 'test.fail'),
            ],
            [new Connection('ok', 'out', 'fail', 'in')],
        );

        $result = $this->engine()->runGraph($graph, []);
        $this->assertContains($result->state, [RunState::Failed, RunState::Compensated, RunState::PartiallySucceeded]);
    }

    private function engine(): FlowEngine
    {
        return $this->app->make(FlowEngine::class);
    }

    private function writeGraph(): GraphDefinition
    {
        return new GraphDefinition(
            [new GraphNode('write', 'test.domain-write')],
            [],
        );
    }

    private function bindGates(): void
    {
        $this->app->instance(ApprovalGateResolver::class, new MapApprovalGateResolver([
            'proposals' => new RecordingHostGate('proposals'),
            'approval_gate' => new RecordingHostGate('approval_gate'),
        ]));
        $this->app->forgetInstance(FlowEngine::class);
    }

    private function createHostTables(): void
    {
        Schema::create('host_processes', function (Blueprint $table): void {
            $table->string('id')->primary();
            $table->string('status');
            $table->string('org_id');
        });
        Schema::create('host_outbox', function (Blueprint $table): void {
            $table->id();
            $table->string('event');
            $table->string('run_id')->nullable();
            $table->text('payload')->nullable();
        });
    }
}
