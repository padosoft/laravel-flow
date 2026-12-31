<?php

declare(strict_types=1);

namespace Padosoft\LaravelFlow\Tests\Unit\Embedded;

use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Padosoft\LaravelFlow\Contracts\DefinitionRepository;
use Padosoft\LaravelFlow\Contracts\ExecutionContextResolver;
use Padosoft\LaravelFlow\Contracts\FlowStore;
use Padosoft\LaravelFlow\Contracts\TenantStamp;
use Padosoft\LaravelFlow\Embedded\ArrayTenantStamp;
use Padosoft\LaravelFlow\Executor\State\NodeState;
use Padosoft\LaravelFlow\Executor\State\RunState;
use Padosoft\LaravelFlow\FlowEngine;
use Padosoft\LaravelFlow\Graph\GraphDefinition;
use Padosoft\LaravelFlow\Graph\GraphNode;
use Padosoft\LaravelFlow\Models\FlowRunNodeRecord;
use Padosoft\LaravelFlow\Models\FlowRunRecord;
use Padosoft\LaravelFlow\Tests\Fixtures\Embedded\DomainWriteNode;
use Padosoft\LaravelFlow\Tests\Fixtures\Embedded\HostContextResolver;
use Padosoft\LaravelFlow\Tests\Fixtures\GraphNodes\PollStatusNode;
use Padosoft\LaravelFlow\Tests\Fixtures\GraphNodes\TimerNode;
use Padosoft\LaravelFlow\Tests\Unit\Persistence\PersistenceTestCase;
use PDOException;

/**
 * Flow engine on PostgreSQL with row security. Skips unless
 * LARAVEL_FLOW_PGSQL=1 and the flow_test database is reachable.
 */
final class EmbeddedPostgresRlsTest extends PersistenceTestCase
{
    private HostContextResolver $hostContext;

    protected function defineEnvironment($app): void
    {
        $app['config']->set('database.default', 'pgsql_flow');
        $app['config']->set('database.connections.pgsql_flow', [
            'driver' => 'pgsql',
            'host' => getenv('LARAVEL_FLOW_PGSQL_HOST') ?: '127.0.0.1',
            'port' => getenv('LARAVEL_FLOW_PGSQL_PORT') ?: '5432',
            'database' => getenv('LARAVEL_FLOW_PGSQL_DATABASE') ?: 'flow_test',
            'username' => getenv('LARAVEL_FLOW_PGSQL_USERNAME') ?: 'flow_app',
            'password' => getenv('LARAVEL_FLOW_PGSQL_PASSWORD') ?: 'flow_app',
            'charset' => 'utf8',
            'prefix' => '',
            'search_path' => 'public',
            'sslmode' => 'prefer',
        ]);
        $app['config']->set('laravel-flow.persistence.enabled', true);
        $app['config']->set('laravel-flow.persistence.mode', 'embedded');
        $app['config']->set('laravel-flow.persistence.tenant_key', 'org_id');
        $app['config']->set('laravel-flow.default_storage', 'pgsql_flow');
        $app['config']->set('queue.default', 'sync');
        $app['config']->set('laravel-flow.nodes.handlers', [DomainWriteNode::class, TimerNode::class, PollStatusNode::class]);
        $app['config']->set('database.connections.pgsql_nobypass', [
            'driver' => 'pgsql',
            'host' => getenv('LARAVEL_FLOW_PGSQL_HOST') ?: '127.0.0.1',
            'port' => getenv('LARAVEL_FLOW_PGSQL_PORT') ?: '5432',
            'database' => getenv('LARAVEL_FLOW_PGSQL_DATABASE') ?: 'flow_test',
            'username' => 'flow_nobypass',
            'password' => 'flow_nobypass',
            'charset' => 'utf8',
            'prefix' => '',
            'search_path' => 'public',
            'sslmode' => 'prefer',
        ]);
        $app['config']->set('database.connections.pgsql_system', [
            'driver' => 'pgsql',
            'host' => getenv('LARAVEL_FLOW_PGSQL_HOST') ?: '127.0.0.1',
            'port' => getenv('LARAVEL_FLOW_PGSQL_PORT') ?: '5432',
            'database' => getenv('LARAVEL_FLOW_PGSQL_DATABASE') ?: 'flow_test',
            'username' => getenv('LARAVEL_FLOW_PGSQL_SYSTEM_USERNAME') ?: 'flow_system',
            'password' => getenv('LARAVEL_FLOW_PGSQL_SYSTEM_PASSWORD') ?: 'flow_system',
            'charset' => 'utf8',
            'prefix' => '',
            'search_path' => 'public',
            'sslmode' => 'prefer',
        ]);
    }

    protected function setUp(): void
    {
        if (getenv('LARAVEL_FLOW_PGSQL') !== '1') {
            $this->markTestSkipped('Set LARAVEL_FLOW_PGSQL=1 to run the PostgreSQL embedded RLS test.');
        }

        $this->resetPostgresSchema();

        parent::setUp();

        try {
            DB::connection('pgsql_flow')->getPdo();
        } catch (PDOException $e) {
            $this->markTestSkipped('PostgreSQL flow_test is not available: '.$e->getMessage());
        }

        $this->dropRowSecurity();
        $this->dropFlowTables();
        $this->migrateFlowTables();
        (require __DIR__.'/../../../database/migrations/2026_12_30_000002_embedded_idempotency_per_tenant.php')->up();

        Schema::dropIfExists('host_processes');
        Schema::create('host_processes', function (Blueprint $table): void {
            $table->string('id')->primary();
            $table->string('status');
            $table->string('org_id');
        });

        DomainWriteNode::$invocations = 0;
        TimerNode::$executions = 0;
        PollStatusNode::$invocations = 0;
        Carbon::setTestNow();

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
        if (getenv('LARAVEL_FLOW_PGSQL') === '1') {
            $this->dropRowSecurity();
            Schema::dropIfExists('host_processes');
        }

        parent::tearDown();
    }

    public function test_flow_run_is_hidden_by_row_security_without_matching_tenant(): void
    {
        $pdo = DB::connection('pgsql_flow')->getPdo();

        foreach (['flow_runs', 'flow_run_nodes', 'host_processes'] as $table) {
            $pdo->exec('ALTER TABLE '.$table.' ENABLE ROW LEVEL SECURITY');
            $pdo->exec('ALTER TABLE '.$table.' FORCE ROW LEVEL SECURITY');
            $pdo->exec('DROP POLICY IF EXISTS '.$table.'_org ON '.$table);
            $pdo->exec("CREATE POLICY {$table}_org ON {$table} USING (org_id = current_setting('app.org_id', true))");
        }

        $graph = new GraphDefinition([new GraphNode('write', 'test.domain-write')], []);

        DB::connection('pgsql_flow')->transaction(function () use ($graph): void {
            DB::connection('pgsql_flow')->statement("SET LOCAL app.org_id = 'org-a'");
            $result = $this->app->make(FlowEngine::class)->runGraph($graph, []);
            $this->assertSame(RunState::Succeeded, $result->state);
        });

        $this->assertSame(1, DomainWriteNode::$invocations);

        $none = DB::connection('pgsql_flow')->transaction(function (): int {
            return (int) FlowRunRecord::query()->count();
        });

        $other = DB::connection('pgsql_flow')->transaction(function (): int {
            DB::connection('pgsql_flow')->statement("SET LOCAL app.org_id = 'org-b'");

            return (int) FlowRunRecord::query()->count();
        });

        $own = DB::connection('pgsql_flow')->transaction(function (): int {
            DB::connection('pgsql_flow')->statement("SET LOCAL app.org_id = 'org-a'");

            return (int) FlowRunRecord::query()->count();
        });

        $this->assertSame(0, $none);
        $this->assertSame(0, $other);
        $this->assertSame(1, $own);
    }

    public function test_timer_sweeper_resumes_under_force_rls_with_the_system_connection(): void
    {
        $this->ensureSystemRole();
        $this->grantSystemRole();

        $pdo = DB::connection('pgsql_flow')->getPdo();

        foreach (['flow_runs', 'flow_run_nodes'] as $table) {
            $pdo->exec('ALTER TABLE '.$table.' ENABLE ROW LEVEL SECURITY');
            $pdo->exec('ALTER TABLE '.$table.' FORCE ROW LEVEL SECURITY');
            $pdo->exec('DROP POLICY IF EXISTS '.$table.'_org ON '.$table);
            $pdo->exec("CREATE POLICY {$table}_org ON {$table} USING (org_id = current_setting('app.org_id', true))");
        }

        $stamp = $this->app->make(TenantStamp::class);
        $this->assertInstanceOf(ArrayTenantStamp::class, $stamp);
        $this->app->instance(ExecutionContextResolver::class, new class($stamp) implements ExecutionContextResolver
        {
            public function __construct(private readonly ArrayTenantStamp $stamp) {}

            public function capture(): array
            {
                return ['org_id' => $this->stamp->tenantId() ?? 'org-a', 'tenant' => $this->stamp->tenantId() ?? 'org-a'];
            }

            public function restore(array $context, \Closure $callback): mixed
            {
                $tenant = isset($context['org_id']) && is_string($context['org_id']) ? $context['org_id'] : 'org-a';
                $previous = $this->stamp->tenantId();
                $this->stamp->setTenantId($tenant);

                try {
                    return DB::connection('pgsql_flow')->transaction(function () use ($callback, $tenant): mixed {
                        DB::connection('pgsql_flow')->statement("SET LOCAL app.org_id = '".$tenant."'");

                        return $callback();
                    });
                } finally {
                    $this->stamp->setTenantId($previous);
                }
            }
        });
        $this->app->forgetInstance(FlowEngine::class);

        Carbon::setTestNow('2026-12-30 10:00:00');
        $graph = new GraphDefinition([new GraphNode('t', 'test.timer', ['seconds' => 60])], []);

        $runId = DB::connection('pgsql_flow')->transaction(function () use ($graph): string {
            DB::connection('pgsql_flow')->statement("SET LOCAL app.org_id = 'org-a'");

            return $this->app->make(FlowEngine::class)->dispatchGraph($graph, []);
        });

        $stamp->setTenantId(null);
        $this->app['config']->set('laravel-flow.embedded.system_connection', null);
        $this->app->forgetInstance(FlowStore::class);

        Carbon::setTestNow('2026-12-30 10:01:01');
        $this->artisan('flow:resume-due-timers --sync')
            ->expectsOutputToContain('embedded.system_connection')
            ->assertExitCode(1);

        $this->app['config']->set('laravel-flow.embedded.system_connection', 'pgsql_system');
        $this->app->forgetInstance(FlowStore::class);
        $this->app->forgetInstance(FlowEngine::class);

        $this->artisan('flow:resume-due-timers --sync')->assertExitCode(0);

        $status = DB::connection('pgsql_flow')->transaction(function () use ($runId): ?string {
            DB::connection('pgsql_flow')->statement("SET LOCAL app.org_id = 'org-a'");

            return FlowRunNodeRecord::query()->where('run_id', $runId)->where('node_id', 't')->value('status');
        });
        $org = DB::connection('pgsql_flow')->transaction(function () use ($runId): ?string {
            DB::connection('pgsql_flow')->statement("SET LOCAL app.org_id = 'org-a'");

            return FlowRunRecord::query()->where('id', $runId)->value('org_id');
        });

        $this->assertSame(NodeState::Succeeded->value, $status);
        $this->assertSame('org-a', $org);
        $this->assertSame(1, TimerNode::$executions);
    }

    public function test_repeat_runs_under_row_security_and_stamps_child_runs(): void
    {
        $pdo = DB::connection('pgsql_flow')->getPdo();

        foreach (['flow_runs', 'flow_run_nodes'] as $table) {
            $pdo->exec('ALTER TABLE '.$table.' ENABLE ROW LEVEL SECURITY');
            $pdo->exec('ALTER TABLE '.$table.' FORCE ROW LEVEL SECURITY');
            $pdo->exec('DROP POLICY IF EXISTS '.$table.'_org ON '.$table);
            $pdo->exec("CREATE POLICY {$table}_org ON {$table} USING (org_id = current_setting('app.org_id', true))");
        }

        DB::connection('pgsql_flow')->transaction(function (): void {
            DB::connection('pgsql_flow')->statement("SET LOCAL app.org_id = 'org-a'");
            $repository = $this->app->make(DefinitionRepository::class);
            $stored = $repository->createDraft('poller', new GraphDefinition([new GraphNode('poll', 'test.poll')], []));
            $repository->publish('poller', $stored->version);
        });

        $graph = new GraphDefinition([
            new GraphNode('repeat', 'flow.repeat', [
                'flow' => 'poller',
                'input' => ['attempt' => 0, 'readyAfter' => 2],
                'until' => ['op' => 'and', 'items' => [['field' => 'poll.status', 'operator' => 'eq', 'value' => 'published']]],
                'maxIterations' => 3,
                'carry' => 'output',
            ]),
        ], []);

        $result = DB::connection('pgsql_flow')->transaction(function () use ($graph) {
            DB::connection('pgsql_flow')->statement("SET LOCAL app.org_id = 'org-a'");

            return $this->app->make(FlowEngine::class)->runGraph($graph, []);
        });

        $this->assertSame(RunState::Succeeded, $result->state);

        $hidden = DB::connection('pgsql_flow')->transaction(function (): int {
            DB::connection('pgsql_flow')->statement("SET LOCAL app.org_id = 'org-b'");

            return (int) FlowRunRecord::query()->count();
        });

        $this->assertSame(0, $hidden);
    }

    public function test_repeat_delay_is_resumed_by_the_sweeper_through_the_system_connection(): void
    {
        $this->ensureSystemRole();
        $this->grantSystemRole();

        $pdo = DB::connection('pgsql_flow')->getPdo();

        foreach (['flow_runs', 'flow_run_nodes'] as $table) {
            $pdo->exec('ALTER TABLE '.$table.' ENABLE ROW LEVEL SECURITY');
            $pdo->exec('ALTER TABLE '.$table.' FORCE ROW LEVEL SECURITY');
            $pdo->exec('DROP POLICY IF EXISTS '.$table.'_org ON '.$table);
            $pdo->exec("CREATE POLICY {$table}_org ON {$table} USING (org_id = current_setting('app.org_id', true))");
        }

        $stamp = $this->app->make(TenantStamp::class);
        $this->assertInstanceOf(ArrayTenantStamp::class, $stamp);
        $this->app->instance(ExecutionContextResolver::class, new class($stamp) implements ExecutionContextResolver
        {
            public function __construct(private readonly ArrayTenantStamp $stamp) {}

            public function capture(): array
            {
                return ['org_id' => $this->stamp->tenantId() ?? 'org-a', 'tenant' => $this->stamp->tenantId() ?? 'org-a'];
            }

            public function restore(array $context, \Closure $callback): mixed
            {
                $tenant = isset($context['org_id']) && is_string($context['org_id']) ? $context['org_id'] : 'org-a';
                $previous = $this->stamp->tenantId();
                $this->stamp->setTenantId($tenant);

                try {
                    return DB::connection('pgsql_flow')->transaction(function () use ($callback, $tenant): mixed {
                        DB::connection('pgsql_flow')->statement("SET LOCAL app.org_id = '".$tenant."'");

                        return $callback();
                    });
                } finally {
                    $this->stamp->setTenantId($previous);
                }
            }
        });
        $this->app->forgetInstance(FlowEngine::class);

        DB::connection('pgsql_flow')->transaction(function (): void {
            DB::connection('pgsql_flow')->statement("SET LOCAL app.org_id = 'org-a'");
            $repository = $this->app->make(DefinitionRepository::class);
            $stored = $repository->createDraft('poller', new GraphDefinition([new GraphNode('poll', 'test.poll')], []));
            $repository->publish('poller', $stored->version);
        });

        Carbon::setTestNow('2026-12-31 10:00:00');
        $graph = new GraphDefinition([
            new GraphNode('repeat', 'flow.repeat', [
                'flow' => 'poller',
                'input' => ['attempt' => 0, 'readyAfter' => 2],
                'until' => ['op' => 'and', 'items' => [['field' => 'poll.status', 'operator' => 'eq', 'value' => 'published']]],
                'maxIterations' => 3,
                'carry' => 'output',
                'delaySeconds' => 1,
            ]),
        ], []);

        $runId = DB::connection('pgsql_flow')->transaction(function () use ($graph): string {
            DB::connection('pgsql_flow')->statement("SET LOCAL app.org_id = 'org-a'");

            return $this->app->make(FlowEngine::class)->dispatchGraph($graph, []);
        });

        $stamp->setTenantId(null);
        $this->app['config']->set('laravel-flow.embedded.system_connection', 'pgsql_system');
        $this->app->forgetInstance(FlowStore::class);
        $this->app->forgetInstance(FlowEngine::class);

        Carbon::setTestNow('2026-12-31 10:00:02');
        $this->artisan('flow:resume-due-timers --sync')->assertExitCode(0);

        $status = DB::connection('pgsql_flow')->transaction(function () use ($runId): ?string {
            DB::connection('pgsql_flow')->statement("SET LOCAL app.org_id = 'org-a'");

            return FlowRunRecord::query()->where('id', $runId)->value('status');
        });

        $this->assertSame(RunState::Succeeded->value, $status);
        $this->assertSame(2, PollStatusNode::$invocations);
    }

    public function test_timer_sweeper_fails_when_system_connection_role_cannot_bypass_rls(): void
    {
        $this->ensureSystemRole();
        $this->ensureNonBypassRole();
        $this->grantSystemRole();
        $this->grantNonBypassRole();

        $pdo = DB::connection('pgsql_flow')->getPdo();

        foreach (['flow_runs', 'flow_run_nodes'] as $table) {
            $pdo->exec('ALTER TABLE '.$table.' ENABLE ROW LEVEL SECURITY');
            $pdo->exec('ALTER TABLE '.$table.' FORCE ROW LEVEL SECURITY');
            $pdo->exec('DROP POLICY IF EXISTS '.$table.'_org ON '.$table);
            $pdo->exec("CREATE POLICY {$table}_org ON {$table} USING (org_id = current_setting('app.org_id', true))");
        }

        $this->app['config']->set('laravel-flow.embedded.system_connection', 'pgsql_nobypass');
        $this->app->forgetInstance(FlowStore::class);

        $this->artisan('flow:resume-due-timers --sync')
            ->expectsOutputToContain('BYPASSRLS')
            ->assertExitCode(1);
    }

    private function ensureSystemRole(): void
    {
        $admin = new \PDO(
            sprintf(
                'pgsql:host=%s;port=%s;dbname=%s',
                getenv('LARAVEL_FLOW_PGSQL_HOST') ?: '127.0.0.1',
                getenv('LARAVEL_FLOW_PGSQL_PORT') ?: '5432',
                getenv('LARAVEL_FLOW_PGSQL_DATABASE') ?: 'flow_test',
            ),
            getenv('LARAVEL_FLOW_PGSQL_ADMIN_USERNAME') ?: 'flow',
            getenv('LARAVEL_FLOW_PGSQL_ADMIN_PASSWORD') ?: 'flow',
        );
        $admin->exec("DO \$\$ BEGIN CREATE ROLE flow_system LOGIN PASSWORD 'flow_system' NOSUPERUSER BYPASSRLS; EXCEPTION WHEN duplicate_object THEN NULL; END \$\$;");
        $admin->exec('GRANT CONNECT ON DATABASE flow_test TO flow_system');
        $admin->exec('GRANT USAGE ON SCHEMA public TO flow_system');
    }

    private function ensureNonBypassRole(): void
    {
        $admin = new \PDO(
            sprintf(
                'pgsql:host=%s;port=%s;dbname=%s',
                getenv('LARAVEL_FLOW_PGSQL_HOST') ?: '127.0.0.1',
                getenv('LARAVEL_FLOW_PGSQL_PORT') ?: '5432',
                getenv('LARAVEL_FLOW_PGSQL_DATABASE') ?: 'flow_test',
            ),
            getenv('LARAVEL_FLOW_PGSQL_ADMIN_USERNAME') ?: 'flow',
            getenv('LARAVEL_FLOW_PGSQL_ADMIN_PASSWORD') ?: 'flow',
        );
        $admin->exec("DO \$\$ BEGIN CREATE ROLE flow_nobypass LOGIN PASSWORD 'flow_nobypass' NOSUPERUSER NOBYPASSRLS; EXCEPTION WHEN duplicate_object THEN NULL; END \$\$;");
        $admin->exec('GRANT CONNECT ON DATABASE flow_test TO flow_nobypass');
        $admin->exec('GRANT USAGE ON SCHEMA public TO flow_nobypass');
    }

    private function grantNonBypassRole(): void
    {
        foreach (['flow_runs', 'flow_run_nodes'] as $table) {
            DB::connection('pgsql_flow')->statement('GRANT SELECT ON TABLE '.$table.' TO flow_nobypass');
        }
    }

    private function grantSystemRole(): void
    {
        foreach (['flow_runs', 'flow_run_nodes', 'flow_audit', 'flow_approvals', 'flow_webhook_outbox'] as $table) {
            DB::connection('pgsql_flow')->statement('GRANT SELECT, UPDATE ON TABLE '.$table.' TO flow_system');
        }
    }

    private function resetPostgresSchema(): void
    {
        try {
            $pdo = new \PDO(
                sprintf(
                    'pgsql:host=%s;port=%s;dbname=%s',
                    getenv('LARAVEL_FLOW_PGSQL_HOST') ?: '127.0.0.1',
                    getenv('LARAVEL_FLOW_PGSQL_PORT') ?: '5432',
                    getenv('LARAVEL_FLOW_PGSQL_DATABASE') ?: 'flow_test',
                ),
                getenv('LARAVEL_FLOW_PGSQL_USERNAME') ?: 'flow_app',
                getenv('LARAVEL_FLOW_PGSQL_PASSWORD') ?: 'flow_app',
            );
        } catch (PDOException $e) {
            $this->markTestSkipped('PostgreSQL flow_test is not available: '.$e->getMessage());
        }

        $pdo->exec('DROP TABLE IF EXISTS host_processes, flow_webhook_outbox, flow_approvals, flow_audit, flow_run_nodes, flow_node_children, flow_node_cache, flow_run_daily_stats, flow_definitions, flow_runs CASCADE');
    }

    private function dropRowSecurity(): void
    {
        foreach (['flow_runs', 'flow_run_nodes', 'host_processes'] as $table) {
            if (! Schema::connection('pgsql_flow')->hasTable($table)) {
                continue;
            }

            DB::connection('pgsql_flow')->statement('DROP POLICY IF EXISTS '.$table.'_org ON '.$table);
            DB::connection('pgsql_flow')->statement('ALTER TABLE '.$table.' NO FORCE ROW LEVEL SECURITY');
            DB::connection('pgsql_flow')->statement('ALTER TABLE '.$table.' DISABLE ROW LEVEL SECURITY');
        }
    }
}
