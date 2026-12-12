<?php

declare(strict_types=1);

namespace Padosoft\LaravelFlow\Node;

/**
 * Optional: a node handler that implements this interface sets its own
 * per-attempt timeout in seconds. It wins over `config.retry.timeout`,
 * `#[Retry(timeout:)]` and `executor.node_timeout_seconds`; 0 disables the
 * timeout for this node.
 *
 * On a queue worker with the pcntl extension the attempt is interrupted with
 * SIGALRM when the time is up (the worker's own alarm is restored afterwards);
 * otherwise the elapsed time is checked when the attempt returns. Either way
 * the node ends in the `timed_out` state.
 *
 * @api
 */
interface DeclaresTimeout
{
    public function timeoutSeconds(): int;
}
