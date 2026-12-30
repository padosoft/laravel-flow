<?php

declare(strict_types=1);

namespace Padosoft\LaravelFlow\Contracts;

/**
 * Explicit node-unit transaction control for embedded stores.
 *
 * {@see FlowStore::transaction()} stays the callback API. A local embedded node
 * must keep the handler and the node row in one unit while retry backoff and
 * inline timer sleep run outside that unit, so the executor begins, commits,
 * and rolls back through this contract instead of opening the connection
 * itself.
 *
 * A store that implements only {@see FlowStore} keeps working: the executor
 * falls back to {@see FlowStore::transaction()} for each attempt and for the
 * final node-row write, and still keeps sleeps outside those callbacks.
 *
 * @api
 */
interface ManagesNodeTransactions
{
    public function beginNodeTransaction(): void;

    public function commitNodeTransaction(): void;

    public function rollBackNodeTransaction(): void;

    public function nodeTransactionLevel(): int;
}
