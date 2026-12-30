<?php

declare(strict_types=1);

namespace Padosoft\LaravelFlow\Contracts;

/**
 * Optional {@see FlowStore} extension: the queued coordinator and the timer
 * resumer take the run row lock through the store, on the store's own
 * connection, instead of opening a parallel connection by name.
 *
 * A custom store used in embedded mode MUST implement this interface so a
 * host whose tables are not named `flow_runs` can still serialize
 * advancement. The default Eloquent store implements it.
 *
 * @api
 */
interface LockableFlowStore extends FlowStore
{
    /**
     * Connection name the store writes on. Null means the application default.
     */
    public function connectionName(): ?string;

    /**
     * `SELECT … FOR UPDATE` the run row on the store connection. Returns the
     * locked row, or null when the run does not exist. Must be called inside
     * {@see FlowStore::transaction()}.
     */
    public function lockRunForUpdate(string $runId): ?object;
}
