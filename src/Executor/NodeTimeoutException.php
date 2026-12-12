<?php

declare(strict_types=1);

namespace Padosoft\LaravelFlow\Executor;

use RuntimeException;

/**
 * A node attempt ran past its timeout; the node ends `timed_out`.
 *
 * @api
 */
final class NodeTimeoutException extends RuntimeException
{
    public function __construct(public readonly int $seconds, ?string $message = null)
    {
        parent::__construct($message ?? sprintf('Node exceeded its %d second timeout.', $seconds));
    }
}
