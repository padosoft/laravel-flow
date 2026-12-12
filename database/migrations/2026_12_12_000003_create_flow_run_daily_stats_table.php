<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasTable('flow_run_daily_stats')) {
            return;
        }

        // Daily outcome counts kept by flow:prune before it deletes old runs.
        Schema::create('flow_run_daily_stats', function (Blueprint $table): void {
            $table->id();
            $table->string('definition_name');
            // flow_definitions row of the run's pinned version; 0 = not pinned.
            $table->unsignedBigInteger('definition_id')->default(0);
            // Day the runs finished (UTC).
            $table->date('date');
            $table->unsignedInteger('succeeded')->default(0);
            $table->unsignedInteger('failed')->default(0);
            $table->unsignedInteger('cancelled')->default(0);
            $table->timestamps();

            $table->unique(['definition_name', 'definition_id', 'date'], 'flow_run_daily_stats_unique');
            $table->index('date');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('flow_run_daily_stats');
    }
};
