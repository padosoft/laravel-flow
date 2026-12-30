<?php

declare(strict_types=1);

namespace Padosoft\LaravelFlow\Tests\Unit\Persistence;

use Illuminate\Database\Migrations\Migration;
use Padosoft\LaravelFlow\Tests\TestCase;

abstract class PersistenceTestCase extends TestCase
{
    /**
     * @var list<Migration>
     */
    private array $flowMigrations = [];

    protected function defineEnvironment($app): void
    {
        $app['config']->set('database.default', 'testing');
        $app['config']->set('database.connections.testing', [
            'database' => ':memory:',
            'driver' => 'sqlite',
            'foreign_key_constraints' => true,
            'prefix' => '',
        ]);
    }

    protected function setUp(): void
    {
        parent::setUp();

        $this->flowMigrations = [
            require __DIR__.'/../../../database/migrations/2026_05_02_000001_create_laravel_flow_tables.php',
            require __DIR__.'/../../../database/migrations/2026_05_04_000002_add_replay_lineage_to_laravel_flow_runs.php',
            require __DIR__.'/../../../database/migrations/2026_05_04_000003_create_laravel_flow_approval_and_webhook_tables.php',
            require __DIR__.'/../../../database/migrations/2026_05_04_000004_add_previous_token_hash_to_flow_approvals.php',
            require __DIR__.'/../../../database/migrations/2026_07_08_000005_create_flow_definitions_table.php',
            require __DIR__.'/../../../database/migrations/2026_07_08_000006_add_definition_version_to_laravel_flow_runs.php',
            require __DIR__.'/../../../database/migrations/2026_07_09_000007_create_flow_run_nodes_table.php',
            require __DIR__.'/../../../database/migrations/2026_07_09_000008_add_graph_columns_to_laravel_flow_runs.php',
            require __DIR__.'/../../../database/migrations/2026_07_09_000009_migrate_flow_steps_to_run_nodes.php',
            require __DIR__.'/../../../database/migrations/2026_07_09_000010_create_flow_node_children_table.php',
            require __DIR__.'/../../../database/migrations/2026_07_09_000011_add_graph_to_laravel_flow_runs.php',
            require __DIR__.'/../../../database/migrations/2026_07_09_000012_create_flow_node_cache_table.php',
            require __DIR__.'/../../../database/migrations/2026_08_23_000001_add_subject_to_flow_runs_table.php',
            require __DIR__.'/../../../database/migrations/2026_09_28_000001_add_active_ports_to_flow_run_nodes.php',
            require __DIR__.'/../../../database/migrations/2026_09_28_000002_add_resume_at_to_flow_run_nodes.php',
            require __DIR__.'/../../../database/migrations/2026_12_12_000001_add_v3_columns_to_flow_runs.php',
            require __DIR__.'/../../../database/migrations/2026_12_12_000002_add_approvers_to_flow_approvals.php',
            require __DIR__.'/../../../database/migrations/2026_12_12_000003_create_flow_run_daily_stats_table.php',
            require __DIR__.'/../../../database/migrations/2026_12_30_000001_add_embedded_mode_columns.php',
        ];
        $this->dropFlowTables();
    }

    protected function tearDown(): void
    {
        $this->dropFlowTables();

        parent::tearDown();
    }

    protected function migrateFlowTables(): void
    {
        foreach ($this->flowMigrations as $migration) {
            $migration->up();
        }
    }

    protected function dropFlowTables(): void
    {
        foreach (array_reverse($this->flowMigrations) as $migration) {
            $migration->down();
        }
    }
}
