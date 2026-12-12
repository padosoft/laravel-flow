<?php

declare(strict_types=1);

namespace Padosoft\LaravelFlow\Approval;

use Padosoft\LaravelFlow\Contracts\ApproverResolver;

/**
 * Default: whoever holds the token may decide (the 2.x behaviour); no
 * approvers are recorded.
 *
 * @api
 */
final class AllowTokenHolderApproverResolver implements ApproverResolver
{
    public function approversFor(string $runId, string $nodeId, array $config): array
    {
        return [];
    }

    public function canApprove(array $actor, string $runId, string $nodeId, array $config): bool
    {
        return true;
    }
}
