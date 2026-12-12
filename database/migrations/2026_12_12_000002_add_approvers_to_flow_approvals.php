<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasTable('flow_approvals') || Schema::hasColumn('flow_approvals', 'approvers')) {
            return;
        }

        Schema::table('flow_approvals', function (Blueprint $table): void {
            // Who may decide this gate: list<{type, id}> from ApproverResolver::approversFor(); null = token holder.
            $table->json('approvers')->nullable();
        });
    }

    public function down(): void
    {
        if (! Schema::hasTable('flow_approvals') || ! Schema::hasColumn('flow_approvals', 'approvers')) {
            return;
        }

        Schema::table('flow_approvals', function (Blueprint $table): void {
            $table->dropColumn('approvers');
        });
    }
};
