<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasTable('flow_runs') && ! Schema::hasColumn('flow_runs', 'org_id')) {
            Schema::table('flow_runs', function (Blueprint $table): void {
                $table->string('org_id')->nullable()->index();
            });
        }

        if (Schema::hasTable('flow_run_nodes') && ! Schema::hasColumn('flow_run_nodes', 'org_id')) {
            Schema::table('flow_run_nodes', function (Blueprint $table): void {
                $table->string('org_id')->nullable()->index();
            });
        }

        if (Schema::hasTable('flow_audit') && ! Schema::hasColumn('flow_audit', 'org_id')) {
            Schema::table('flow_audit', function (Blueprint $table): void {
                $table->string('org_id')->nullable()->index();
            });
        }

        if (Schema::hasTable('flow_approvals') && ! Schema::hasColumn('flow_approvals', 'org_id')) {
            Schema::table('flow_approvals', function (Blueprint $table): void {
                $table->string('org_id')->nullable()->index();
            });
        }

        if (Schema::hasTable('flow_webhook_outbox')) {
            Schema::table('flow_webhook_outbox', function (Blueprint $table): void {
                if (! Schema::hasColumn('flow_webhook_outbox', 'org_id')) {
                    $table->string('org_id')->nullable()->index();
                }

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
        if (Schema::hasTable('flow_webhook_outbox')) {
            Schema::table('flow_webhook_outbox', function (Blueprint $table): void {
                if (Schema::hasColumn('flow_webhook_outbox', 'org_id')) {
                    $table->dropIndex(['org_id']);
                }

                $drop = [];

                foreach (['lease_owner', 'lease_epoch', 'org_id'] as $column) {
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
            if (Schema::hasTable($tableName) && Schema::hasColumn($tableName, 'org_id')) {
                Schema::table($tableName, function (Blueprint $table): void {
                    $table->dropIndex(['org_id']);
                    $table->dropColumn('org_id');
                });
            }
        }
    }
};
