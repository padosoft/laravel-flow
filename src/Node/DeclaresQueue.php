<?php

declare(strict_types=1);

namespace Padosoft\LaravelFlow\Node;

/**
 * Optional: a node handler that implements this interface runs its queued
 * node job on its own queue (e.g. slow AI nodes on `automazioni-ai`) instead
 * of the run's queue. Returning null keeps the run's queue. The run's
 * coordinator jobs always stay on the run's queue.
 *
 * @api
 */
interface DeclaresQueue
{
    public function queue(): ?string;
}
