<?php

declare(strict_types=1);

namespace Padosoft\LaravelFlow\Exceptions;

use Padosoft\LaravelFlow\Contracts\ApproverResolver;

/**
 * The actor passed to resume/reject is not allowed to decide this approval
 * gate ({@see ApproverResolver::canApprove()}).
 * The token was NOT consumed.
 *
 * @api
 */
final class ApproverNotAllowedException extends FlowExecutionException
{
    public function __construct(
        public readonly string $runId,
        public readonly string $nodeId,
    ) {
        parent::__construct(sprintf('This actor is not allowed to decide approval gate [%s] of run [%s].', $nodeId, $runId));
    }
}
