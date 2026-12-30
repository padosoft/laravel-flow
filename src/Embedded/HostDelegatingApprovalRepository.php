<?php

declare(strict_types=1);

namespace Padosoft\LaravelFlow\Embedded;

use DateTimeInterface;
use Padosoft\LaravelFlow\Contracts\ApprovalRepository;
use Padosoft\LaravelFlow\Models\FlowApprovalRecord;

/**
 * Embedded-mode approval repository: Flow does not persist a second
 * decision in `flow_approvals`. Pause state lives on the node row and on
 * the host gate. Token APIs are unused; the host resumes through
 * `FlowEngine::resumeFromHostGate()`.
 *
 * @internal
 */
final class HostDelegatingApprovalRepository implements ApprovalRepository
{
    public function createPending(
        string $id,
        string $runId,
        string $stepName,
        string $tokenHash,
        DateTimeInterface $expiresAt,
        array $payload = [],
    ): FlowApprovalRecord {
        $record = new FlowApprovalRecord;
        $record->forceFill([
            'id' => $id,
            'run_id' => $runId,
            'step_name' => $stepName,
            'status' => FlowApprovalRecord::STATUS_PENDING,
            'token_hash' => $tokenHash,
            'payload' => $payload === [] ? null : $payload,
            'expires_at' => $expiresAt,
        ]);

        return $record;
    }

    public function findPendingByTokenHash(string $tokenHash): ?FlowApprovalRecord
    {
        return null;
    }

    public function consumePending(
        string $tokenHash,
        string $status,
        array $actor = [],
        array $payload = [],
        ?DateTimeInterface $decidedAt = null,
    ): ?FlowApprovalRecord {
        return null;
    }

    public function expirePending(string $tokenHash, DateTimeInterface $decidedAt): ?FlowApprovalRecord
    {
        return null;
    }

    public function expirePendingForRun(string $runId, DateTimeInterface $decidedAt): int
    {
        return 0;
    }
}
