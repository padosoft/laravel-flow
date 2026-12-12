<?php

declare(strict_types=1);

namespace Padosoft\LaravelFlow\Tests\Fixtures\Approval;

use Padosoft\LaravelFlow\Contracts\ApproverResolver;

/**
 * Reads the approvers from the gate's config (`approver_user_id`) and lets
 * only that user decide.
 */
final class ConfigApproverResolver implements ApproverResolver
{
    public function approversFor(string $runId, string $nodeId, array $config): array
    {
        $id = $config['approver_user_id'] ?? null;

        return is_scalar($id) ? [['type' => 'user', 'id' => (string) $id]] : [];
    }

    public function canApprove(array $actor, string $runId, string $nodeId, array $config): bool
    {
        $id = $config['approver_user_id'] ?? null;

        return is_scalar($id) && isset($actor['user_id']) && is_scalar($actor['user_id']) && (string) $actor['user_id'] === (string) $id;
    }
}
