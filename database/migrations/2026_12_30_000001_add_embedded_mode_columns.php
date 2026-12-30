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
                Schema::table($tableName, function (Blueprint $table) use ($tenantKey): void {
                    $table->string($tenantKey)->nullable()->index();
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
                if (Schema::hasColumn('flow_webhook_outbox', $tenantKey)) {
                    $table->dropIndex([$tenantKey]);
                }

                $drop = [];

                foreach (['lease_owner', 'lease_epoch', $tenantKey] as $column) {
                    if (Schema::hasColumn('flow_webhook_outbox', $column)) {
                        $drop[] = $column;
                    }
                }

                if ($drop !== []) {
                    $table->dropColumn($drop);
                }
            });
        }

        foreach (['flow_approvals', 'flow_audit', 'flow_run_nodes', 'flow_runs'] as $tableName) {
            if (Schema::hasTable($tableName) && Schema::hasColumn($tableName, $tenantKey)) {
                Schema::table($tableName, function (Blueprint $table) use ($tenantKey): void {
                    $table->dropIndex([$tenantKey]);
                    $table->dropColumn($tenantKey);
                });
            }
        }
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
