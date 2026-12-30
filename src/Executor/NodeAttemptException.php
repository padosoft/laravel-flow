<?php

declare(strict_types=1);

namespace Padosoft\LaravelFlow\Executor;

use Padosoft\LaravelFlow\Node\NodeResult;
use RuntimeException;

/**
 * Rolls back one embedded node attempt so a retry does not keep partial
 * domain writes from the failed attempt.
 *
 * @internal
 */
final class NodeAttemptException extends RuntimeException
{
    public function __construct(
        public readonly NodeResult $result,
    ) {
        parent::__construct($result->error?->getMessage() ?? 'Node attempt failed.');
    }
}
