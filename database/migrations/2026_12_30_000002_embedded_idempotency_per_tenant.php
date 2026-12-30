<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Publish only with the `laravel-flow-embedded-migrations` tag. Owned-store
 * deployments keep the global unique on `flow_runs.idempotency_key`.
 */
return new class extends Migration
{
    public function up(): void
    {
        $tenantKey = $this->tenantKey();

        if (! Schema::hasTable('flow_runs') || ! Schema::hasColumn('flow_runs', $tenantKey)) {
            return;
        }

        Schema::table('flow_runs', function (Blueprint $table) use ($tenantKey): void {
            $table->dropUnique(['idempotency_key']);
            $table->unique([$tenantKey, 'idempotency_key']);
        });
    }

    public function down(): void
    {
        $tenantKey = $this->tenantKey();

        if (! Schema::hasTable('flow_runs')) {
            return;
        }

        Schema::table('flow_runs', function (Blueprint $table) use ($tenantKey): void {
            $table->dropUnique([$tenantKey, 'idempotency_key']);
            $table->unique(['idempotency_key']);
        });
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
