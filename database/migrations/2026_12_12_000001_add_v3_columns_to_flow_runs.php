<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasTable('flow_runs') || Schema::hasColumn('flow_runs', 'root_run_id')) {
            return;
        }

        Schema::table('flow_runs', function (Blueprint $table): void {
            // Host metadata (e.g. automazione_id / esecuzione_id), carried by events.
            $table->json('metadata')->nullable();
            // Host execution context captured at dispatch (e.g. the tenant), restored in every job.
            $table->json('execution_context')->nullable();
            // Per-run limits: {max_steps, max_fan_out}.
            $table->json('limits')->nullable();
            // Queue the run's jobs are pushed on (null = executor.queue).
            $table->string('queue')->nullable();
            // First run of a retry chain; a fresh run is its own root.
            $table->string('root_run_id', 36)->nullable()->index();
        });
    }

    public function down(): void
    {
        if (! Schema::hasTable('flow_runs') || ! Schema::hasColumn('flow_runs', 'root_run_id')) {
            return;
        }

        Schema::table('flow_runs', function (Blueprint $table): void {
            $table->dropIndex(['root_run_id']);
            $table->dropColumn(['metadata', 'execution_context', 'limits', 'queue', 'root_run_id']);
        });
    }
};
