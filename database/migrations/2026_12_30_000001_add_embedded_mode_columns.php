<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        $tenantKey = $this->tenantKey();

        foreach (['flow_runs', 'flow_run_nodes', 'flow_audit', 'flow_approvals', 'flow_webhook_outbox'] as $tableName) {
            if (Schema::hasTable($tableName) && ! Schema::hasColumn($tableName, $tenantKey)) {
                Schema::table($tableName, function (Blueprint $table) use ($tableName, $tenantKey): void {
                    $table->string($tenantKey)->nullable();
                    $table->index($tenantKey, $this->indexName($tableName));
                });
            }
        }

        if (Schema::hasTable('flow_webhook_outbox')) {
            Schema::table('flow_webhook_outbox', function (Blueprint $table): void {
                if (! Schema::hasColumn('flow_webhook_outbox', 'lease_epoch')) {
                    $table->unsignedInteger('lease_epoch')->nullable()->default(0);
                }

                if (! Schema::hasColumn('flow_webhook_outbox', 'lease_owner')) {
                    $table->string('lease_owner', 64)->nullable();
                }
            });
        }
    }

    public function down(): void
    {
        $tenantKey = $this->tenantKey();

        if (Schema::hasTable('flow_webhook_outbox')) {
            Schema::table('flow_webhook_outbox', function (Blueprint $table) use ($tenantKey): void {
                $dropTenant = $this->hasIndex('flow_webhook_outbox', $this->indexName('flow_webhook_outbox'));

                if ($dropTenant) {
                    $table->dropIndex($this->indexName('flow_webhook_outbox'));
                }

                $drop = [];

                foreach (['lease_owner', 'lease_epoch'] as $column) {
                    if (Schema::hasColumn('flow_webhook_outbox', $column)) {
                        $drop[] = $column;
                    }
                }

                if ($dropTenant && Schema::hasColumn('flow_webhook_outbox', $tenantKey)) {
                    $drop[] = $tenantKey;
                }

                if ($drop !== []) {
                    $table->dropColumn($drop);
                }
            });
        }

        foreach (['flow_approvals', 'flow_audit', 'flow_run_nodes', 'flow_runs'] as $tableName) {
            if (! Schema::hasTable($tableName) || ! $this->hasIndex($tableName, $this->indexName($tableName))) {
                continue;
            }

            Schema::table($tableName, function (Blueprint $table) use ($tableName, $tenantKey): void {
                $table->dropIndex($this->indexName($tableName));

                if (Schema::hasColumn($tableName, $tenantKey)) {
                    $table->dropColumn($tenantKey);
                }
            });
        }
    }

    private function indexName(string $table): string
    {
        return $table.'_laravel_flow_embedded_tenant';
    }

    private function hasIndex(string $table, string $name): bool
    {
        foreach (Schema::getIndexes($table) as $index) {
            if (($index['name'] ?? null) === $name) {
                return true;
            }
        }

        return false;
    }

    private function tenantKey(): string
    {
        try {
            $configured = config('laravel-flow.persistence.tenant_key', 'org_id');
        } catch (Throwable) {
            return 'org_id';
        }

        if (is_string($configured) && preg_match('/^[A-Za-z_][A-Za-z0-9_]*$/', $configured) === 1) {
            return $configured;
        }

        return 'org_id';
    }
};
