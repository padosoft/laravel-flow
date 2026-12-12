<?php

declare(strict_types=1);

namespace Padosoft\LaravelFlow\Tests\Unit\Persistence;

use Illuminate\Database\QueryException;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Date;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Padosoft\LaravelFlow\Contracts\DefinitionRepository;
use Padosoft\LaravelFlow\FlowRun;
use Padosoft\LaravelFlow\Graph\GraphDefinition;
use Padosoft\LaravelFlow\Graph\GraphNode;
use Padosoft\LaravelFlow\Persistence\FlowPruner;

final class PruneFlowRunsCommandTest extends PersistenceTestCase
{
    public function test_prune_command_deletes_only_old_terminal_runs_and_related_rows(): void
    {
        $this->migrateFlowTables();
        $now = Carbon::parse('2026-05-03 12:00:00');
        Date::setTestNow($now);

        try {
            $this->insertRunGraph('old-succeeded', FlowRun::STATUS_SUCCEEDED, '2026-03-01 10:00:00');
            $this->insertRunGraph('recent-succeeded', FlowRun::STATUS_SUCCEEDED, '2026-04-20 10:00:00');
            $this->insertRunGraph('running-old', FlowRun::STATUS_RUNNING, null);
            $this->insertRunGraph('cutoff-succeeded', FlowRun::STATUS_SUCCEEDED, '2026-04-03 12:00:00');

            $this->artisan('flow:prune', [
                '--days' => '30',
                '--force' => true,
            ])->assertExitCode(0);
        } finally {
            Date::setTestNow();
        }

        $this->assertRunMissing('old-succeeded');
        $this->assertRelatedRowsMissing('old-succeeded');

        foreach (['recent-succeeded', 'running-old', 'cutoff-succeeded'] as $runId) {
            $this->assertRunExists($runId);
            $this->assertRelatedRowsExist($runId);
        }
    }

    public function test_prune_command_can_dry_run_from_configured_retention(): void
    {
        $this->migrateFlowTables();
        $this->app['config']->set('laravel-flow.persistence.retention.days', '30');
        Date::setTestNow(Carbon::parse('2026-05-03 12:00:00'));

        try {
            $this->insertRunGraph('old-failed', FlowRun::STATUS_FAILED, '2026-03-01 10:00:00');

            $this->artisan('flow:prune', [
                '--dry-run' => true,
            ])
                ->expectsOutputToContain('Matched 1 flow run(s), 1 step row(s), and 1 audit row(s)')
                ->assertExitCode(0);
        } finally {
            Date::setTestNow();
        }

        $this->assertRunExists('old-failed');
        $this->assertRelatedRowsExist('old-failed');
    }

    public function test_prune_command_requires_positive_retention_days(): void
    {
        $this->migrateFlowTables();

        $this->artisan('flow:prune')
            ->expectsOutputToContain('Set --days to a positive integer')
            ->assertExitCode(1);

        $this->artisan('flow:prune', [
            '--days' => '0',
        ])
            ->expectsOutputToContain('Set --days to a positive integer')
            ->assertExitCode(1);
    }

    public function test_prune_command_fails_cleanly_when_persistence_tables_are_missing(): void
    {
        $this->artisan('flow:prune', [
            '--days' => '30',
        ])
            ->expectsOutputToContain('Laravel Flow persistence tables were not found')
            ->assertExitCode(1);
    }

    public function test_prune_command_fails_cleanly_when_database_connection_is_invalid(): void
    {
        $this->artisan('flow:prune', [
            '--database' => 'missing-flow-connection',
            '--days' => '30',
        ])
            ->expectsOutputToContain('Laravel Flow could not access the selected persistence database connection')
            ->assertExitCode(1);
    }

    public function test_prune_aggregates_counts_before_deleting(): void
    {
        $this->migrateFlowTables();
        Date::setTestNow(Carbon::parse('2026-05-03 12:00:00'));

        try {
            foreach (['s1', 's2', 's3'] as $id) {
                $this->insertRunGraph($id, FlowRun::STATUS_SUCCEEDED, '2026-03-01 10:00:00');
            }
            $this->insertRunGraph('f1', FlowRun::STATUS_FAILED, '2026-03-01 11:00:00');
            $this->insertRunGraph('f2', 'dead_letter', '2026-03-01 12:00:00');
            $this->insertRunGraph('c1', FlowRun::STATUS_ABORTED, '2026-03-01 13:00:00');

            $this->artisan('flow:prune', ['--days' => '30', '--force' => true])->assertExitCode(0);
        } finally {
            Date::setTestNow();
        }

        $this->assertSame(0, DB::table('flow_runs')->count());
        $rows = DB::table('flow_run_daily_stats')->get();
        $this->assertCount(1, $rows);
        $row = $rows->first();
        $this->assertSame('flow.prune', $row->definition_name);
        $this->assertSame(0, (int) $row->definition_id);
        $this->assertSame('2026-03-01', substr((string) $row->date, 0, 10));
        $this->assertSame([3, 2, 1], [(int) $row->succeeded, (int) $row->failed, (int) $row->cancelled]);
    }

    public function test_prune_adds_to_existing_daily_row(): void
    {
        $this->migrateFlowTables();
        Date::setTestNow(Carbon::parse('2026-05-03 12:00:00'));

        try {
            $this->insertRunGraph('a', FlowRun::STATUS_SUCCEEDED, '2026-03-01 10:00:00');
            $this->artisan('flow:prune', ['--days' => '30', '--force' => true])->assertExitCode(0);
            $this->insertRunGraph('b', FlowRun::STATUS_SUCCEEDED, '2026-03-01 18:00:00');
            $this->insertRunGraph('c', 'partially_succeeded', '2026-03-01 19:00:00');
            $this->artisan('flow:prune', ['--days' => '30', '--force' => true])->assertExitCode(0);
        } finally {
            Date::setTestNow();
        }

        $row = DB::table('flow_run_daily_stats')->sole();
        $this->assertSame([2, 1, 0], [(int) $row->succeeded, (int) $row->failed, (int) $row->cancelled]);
    }

    public function test_dry_run_writes_no_aggregates(): void
    {
        $this->migrateFlowTables();
        Date::setTestNow(Carbon::parse('2026-05-03 12:00:00'));

        try {
            $this->insertRunGraph('a', FlowRun::STATUS_SUCCEEDED, '2026-03-01 10:00:00');
            $result = (new FlowPruner(null))->prune(Date::now()->subDays(30)->toDateTimeImmutable(), 500, true);
        } finally {
            Date::setTestNow();
        }

        $this->assertSame(1, $result->runs);
        $this->assertSame(0, $result->aggregatedRuns);
        $this->assertSame(0, DB::table('flow_run_daily_stats')->count());
        $this->assertRunExists('a');
    }

    public function test_runs_of_different_versions_get_their_definition_id(): void
    {
        $this->migrateFlowTables();
        $repository = $this->app->make(DefinitionRepository::class);
        $graph = new GraphDefinition([new GraphNode('n', 'flow.merge')], []);
        $v1 = $repository->createDraft('automazione', $graph);
        $v2 = $repository->createDraft('automazione', $graph);
        Date::setTestNow(Carbon::parse('2026-05-03 12:00:00'));

        try {
            $this->insertRunGraph('r1', FlowRun::STATUS_SUCCEEDED, '2026-03-01 10:00:00', 'automazione', 1);
            $this->insertRunGraph('r2', FlowRun::STATUS_FAILED, '2026-03-01 10:00:00', 'automazione', 2);
            $result = (new FlowPruner(null))->prune(Date::now()->subDays(30)->toDateTimeImmutable());
        } finally {
            Date::setTestNow();
        }

        $this->assertSame(2, $result->aggregatedRuns);
        $byId = DB::table('flow_run_daily_stats')->get()->keyBy(static fn (object $row): int => (int) $row->definition_id);
        $this->assertSame(1, (int) $byId[$v1->id]->succeeded);
        $this->assertSame(1, (int) $byId[$v2->id]->failed);
    }

    public function test_chunk_failure_rolls_back_both_delete_and_aggregate(): void
    {
        $this->migrateFlowTables();
        Date::setTestNow(Carbon::parse('2026-05-03 12:00:00'));
        $this->insertRunGraph('a', FlowRun::STATUS_SUCCEEDED, '2026-03-01 10:00:00');
        Schema::drop('flow_audit');

        try {
            (new FlowPruner(null))->prune(Date::now()->subDays(30)->toDateTimeImmutable());
            $this->fail('expected the chunk to fail');
        } catch (QueryException) {
        } finally {
            Date::setTestNow();
        }

        $this->assertRunExists('a');
        $this->assertSame(1, DB::table('flow_run_nodes')->where('run_id', 'a')->count());
        $this->assertSame(0, DB::table('flow_run_daily_stats')->count());
    }

    private function insertRunGraph(string $runId, string $status, ?string $finishedAt, string $definition = 'flow.prune', ?int $version = null): void
    {
        $timestamp = Carbon::parse('2026-03-01 09:00:00');

        DB::table('flow_runs')->insert([
            'created_at' => $timestamp,
            'definition_name' => $definition,
            'definition_version' => $version,
            'dry_run' => false,
            'finished_at' => $finishedAt === null ? null : Carbon::parse($finishedAt),
            'id' => $runId,
            'input' => json_encode(['safe' => true]),
            'started_at' => $timestamp,
            'status' => $status,
            'updated_at' => $timestamp,
        ]);

        DB::table('flow_run_nodes')->insert([
            'created_at' => $timestamp,
            'dry_run_skipped' => false,
            'handler' => 'Tests\\Handler',
            'node_id' => 'step-one',
            'node_type' => 'legacy.step',
            'run_id' => $runId,
            'sequence' => 1,
            'started_at' => $timestamp,
            'status' => $status === FlowRun::STATUS_RUNNING ? 'running' : 'succeeded',
            'updated_at' => $timestamp,
        ]);

        DB::table('flow_audit')->insert([
            'created_at' => $timestamp,
            'event' => 'FlowStepCompleted',
            'occurred_at' => $timestamp,
            'payload' => json_encode(['status' => 'succeeded']),
            'run_id' => $runId,
            'step_name' => 'step-one',
        ]);
    }

    private function assertRunExists(string $runId): void
    {
        $this->assertSame(1, (int) DB::table('flow_runs')->where('id', $runId)->count());
    }

    private function assertRunMissing(string $runId): void
    {
        $this->assertSame(0, (int) DB::table('flow_runs')->where('id', $runId)->count());
    }

    private function assertRelatedRowsExist(string $runId): void
    {
        $this->assertSame(1, (int) DB::table('flow_run_nodes')->where('run_id', $runId)->count());
        $this->assertSame(1, (int) DB::table('flow_audit')->where('run_id', $runId)->count());
    }

    private function assertRelatedRowsMissing(string $runId): void
    {
        $this->assertSame(0, (int) DB::table('flow_run_nodes')->where('run_id', $runId)->count());
        $this->assertSame(0, (int) DB::table('flow_audit')->where('run_id', $runId)->count());
    }
}
