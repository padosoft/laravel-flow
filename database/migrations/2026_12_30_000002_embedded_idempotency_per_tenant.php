<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Run ONLY when opting into embedded mode on the Flow tables. Owned-store
 * deployments keep the global unique on `flow_runs.idempotency_key`.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasTable('flow_runs') || ! Schema::hasColumn('flow_runs', 'org_id')) {
            return;
        }

        Schema::table('flow_runs', function (Blueprint $table): void {
            $table->dropUnique(['idempotency_key']);
            $table->unique(['org_id', 'idempotency_key']);
        });
    }

    public function down(): void
    {
        if (! Schema::hasTable('flow_runs')) {
            return;
        }

        Schema::table('flow_runs', function (Blueprint $table): void {
            $table->dropUnique(['org_id', 'idempotency_key']);
            $table->unique(['idempotency_key']);
        });
    }
};
