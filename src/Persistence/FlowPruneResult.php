<?php

declare(strict_types=1);

namespace Padosoft\LaravelFlow\Persistence;

/**
 * @internal
 */
final class FlowPruneResult
{
    public function __construct(
        public readonly int $runs,
        public readonly int $steps,
        public readonly int $audit,
        // Runs counted into flow_run_daily_stats before deletion (0 on a dry run).
        public readonly int $aggregatedRuns = 0,
    ) {}

    public function total(): int
    {
        return $this->runs + $this->steps + $this->audit;
    }
}
