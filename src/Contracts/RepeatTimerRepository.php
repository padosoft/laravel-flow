<?php

declare(strict_types=1);

namespace Padosoft\LaravelFlow\Contracts;

use DateTimeInterface;

/**
 * Optional timer extension for `flow.repeat`: a due delay re-opens the node
 * so the handler can spawn the next iteration, instead of completing it.
 *
 * @internal
 */
interface RepeatTimerRepository
{
    public function reopenRepeatTimer(string $runId, string $nodeId, DateTimeInterface $now): bool;

    public function isReopenedRepeatTimer(string $runId, string $nodeId): bool;
}
