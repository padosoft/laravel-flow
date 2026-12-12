<?php

declare(strict_types=1);

namespace Padosoft\LaravelFlow\Persistence;

use Carbon\CarbonImmutable;
use DateTimeInterface;
use Illuminate\Database\ConnectionInterface;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use InvalidArgumentException;
use Padosoft\LaravelFlow\FlowRun;

/**
 * @internal
 */
final class FlowPruner
{
    /**
     * @var list<string>
     */
    private const TERMINAL_STATUSES = [
        FlowRun::STATUS_ABORTED,
        FlowRun::STATUS_COMPENSATED,
        FlowRun::STATUS_FAILED,
        FlowRun::STATUS_SUCCEEDED,
        // Graph-engine terminal states (2.x never pruned them).
        'partially_succeeded',
        'dead_letter',
    ];

    /**
     * Run status -> daily stats column.
     *
     * @var array<string, 'succeeded'|'failed'|'cancelled'>
     */
    private const OUTCOME = [
        FlowRun::STATUS_SUCCEEDED => 'succeeded',
        FlowRun::STATUS_FAILED => 'failed',
        'dead_letter' => 'failed',
        'partially_succeeded' => 'failed',
        FlowRun::STATUS_COMPENSATED => 'failed',
        FlowRun::STATUS_ABORTED => 'cancelled',
    ];

    public function __construct(
        private readonly ?string $connection,
    ) {}

    public function prune(DateTimeInterface $finishedBefore, int $chunkSize = 500, bool $dryRun = false): FlowPruneResult
    {
        if ($chunkSize < 1) {
            throw new InvalidArgumentException('Flow prune chunk size must be at least 1.');
        }

        $connection = DB::connection($this->connection);

        $runs = 0;
        $steps = 0;
        $audit = 0;
        $aggregated = 0;
        $afterFinishedAt = null;
        $afterId = null;

        while (true) {
            $batch = $this->matchingRunIdBatch(
                $connection,
                $finishedBefore,
                $chunkSize,
                $dryRun ? $afterFinishedAt : null,
                $dryRun ? $afterId : null,
            );

            if ($batch->isEmpty()) {
                break;
            }

            $runIds = $batch
                ->pluck('id')
                ->map(static fn (mixed $id): string => (string) $id)
                ->all();

            if ($runIds === []) {
                break;
            }

            if ($dryRun) {
                $runs += count($runIds);
                $steps += (int) $connection->table('flow_run_nodes')
                    ->whereIn('run_id', $runIds)
                    ->count();
                $audit += (int) $connection->table('flow_audit')
                    ->whereIn('run_id', $runIds)
                    ->count();

                /** @var \stdClass $last */
                $last = $batch->last();
                $afterFinishedAt = (string) $last->finished_at;
                $afterId = (string) $last->id;

                continue;
            }

            // Aggregate and delete in ONE transaction: a failure leaves both
            // the runs and the counts as they were.
            $connection->transaction(function (ConnectionInterface $connection) use ($runIds, &$runs, &$steps, &$audit, &$aggregated): void {
                $aggregated += $this->aggregate($connection, $runIds);

                $steps += (int) $connection->table('flow_run_nodes')
                    ->whereIn('run_id', $runIds)
                    ->delete();

                $audit += (int) $connection->table('flow_audit')
                    ->whereIn('run_id', $runIds)
                    ->delete();

                $runs += (int) $connection->table('flow_runs')
                    ->whereIn('id', $runIds)
                    ->delete();
            });
        }

        return new FlowPruneResult($runs, $steps, $audit, $aggregated);
    }

    /**
     * Add the outcome of these runs to flow_run_daily_stats, keyed by
     * definition name, pinned version row (0 = not pinned) and finish day (UTC).
     *
     * @param  array<string>  $runIds
     */
    private function aggregate(ConnectionInterface $connection, array $runIds): int
    {
        $rows = $connection->table('flow_runs')
            ->select(['definition_name', 'definition_version', 'status', 'finished_at'])
            ->whereIn('id', $runIds)
            ->get();

        /** @var array<string, array{name: string, version: int|null, date: string, succeeded: int, failed: int, cancelled: int}> $groups */
        $groups = [];
        $counted = 0;

        foreach ($rows as $row) {
            $column = self::OUTCOME[(string) $row->status] ?? null;

            if ($column === null || $row->finished_at === null) {
                continue;
            }

            $version = is_numeric($row->definition_version) ? (int) $row->definition_version : null;
            $date = CarbonImmutable::parse((string) $row->finished_at)->utc()->toDateString();
            $key = $row->definition_name."\0".($version ?? '')."\0".$date;
            $groups[$key] ??= ['name' => (string) $row->definition_name, 'version' => $version, 'date' => $date, 'succeeded' => 0, 'failed' => 0, 'cancelled' => 0];
            $groups[$key][$column]++;
            $counted++;
        }

        $definitionIds = [];
        $now = CarbonImmutable::now();

        foreach ($groups as $group) {
            $versionKey = $group['name']."\0".($group['version'] ?? '');

            if (! array_key_exists($versionKey, $definitionIds)) {
                $definitionIds[$versionKey] = $group['version'] === null ? 0 : (int) ($connection->table('flow_definitions')
                    ->where('name', $group['name'])
                    ->where('version', $group['version'])
                    ->value('id') ?? 0);
            }

            $definitionId = $definitionIds[$versionKey];
            $existing = $connection->table('flow_run_daily_stats')
                ->where('definition_name', $group['name'])
                ->where('definition_id', $definitionId)
                ->where('date', $group['date'])
                ->lockForUpdate()
                ->first();

            if ($existing === null) {
                $connection->table('flow_run_daily_stats')->insert([
                    'definition_name' => $group['name'],
                    'definition_id' => $definitionId,
                    'date' => $group['date'],
                    'succeeded' => $group['succeeded'],
                    'failed' => $group['failed'],
                    'cancelled' => $group['cancelled'],
                    'created_at' => $now,
                    'updated_at' => $now,
                ]);

                continue;
            }

            $connection->table('flow_run_daily_stats')->where('id', $existing->id)->update([
                'succeeded' => (int) $existing->succeeded + $group['succeeded'],
                'failed' => (int) $existing->failed + $group['failed'],
                'cancelled' => (int) $existing->cancelled + $group['cancelled'],
                'updated_at' => $now,
            ]);
        }

        return $counted;
    }

    /**
     * @return Collection<int, \stdClass>
     */
    private function matchingRunIdBatch(
        ConnectionInterface $connection,
        DateTimeInterface $finishedBefore,
        int $chunkSize,
        ?string $afterFinishedAt,
        ?string $afterId,
    ): Collection {
        return $this->matchingRunIds($connection, $finishedBefore, $afterFinishedAt, $afterId)
            ->orderBy('finished_at')
            ->orderBy('id')
            ->limit($chunkSize)
            ->get();
    }

    private function matchingRunIds(
        ConnectionInterface $connection,
        DateTimeInterface $finishedBefore,
        ?string $afterFinishedAt,
        ?string $afterId,
    ): Builder {
        $query = $connection->table('flow_runs')
            ->select(['id', 'finished_at'])
            ->whereNotNull('finished_at')
            ->where('finished_at', '<', $finishedBefore)
            ->whereIn('status', self::TERMINAL_STATUSES);

        if ($afterFinishedAt !== null && $afterId !== null) {
            $query->where(function (Builder $query) use ($afterFinishedAt, $afterId): void {
                $query->where('finished_at', '>', $afterFinishedAt)
                    ->orWhere(function (Builder $query) use ($afterFinishedAt, $afterId): void {
                        $query->where('finished_at', '=', $afterFinishedAt)
                            ->where('id', '>', $afterId);
                    });
            });
        }

        return $query;
    }
}
