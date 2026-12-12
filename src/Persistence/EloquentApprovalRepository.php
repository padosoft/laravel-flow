<?php

declare(strict_types=1);

namespace Padosoft\LaravelFlow\Persistence;

use DateTimeInterface;
use InvalidArgumentException;
use Padosoft\LaravelFlow\Contracts\ApprovalDecisionRepository;
use Padosoft\LaravelFlow\Contracts\ApprovalRepository;
use Padosoft\LaravelFlow\Contracts\ApproverAwareApprovalRepository;
use Padosoft\LaravelFlow\Contracts\PayloadRedactor;
use Padosoft\LaravelFlow\Contracts\RedactorAwareApprovalRepository;
use Padosoft\LaravelFlow\Models\FlowApprovalRecord;
use Padosoft\LaravelFlow\Models\FlowRunRecord;

/**
 * @internal
 */
final class EloquentApprovalRepository implements ApprovalDecisionRepository, ApprovalRepository, ApproverAwareApprovalRepository, RedactorAwareApprovalRepository
{
    public function __construct(
        private readonly ?string $connection,
        private readonly PayloadRedactor $redactor,
    ) {}

    public function withPayloadRedactor(PayloadRedactor $redactor): self
    {
        return new self($this->connection, $redactor);
    }

    public function createPending(
        string $id,
        string $runId,
        string $stepName,
        string $tokenHash,
        DateTimeInterface $expiresAt,
        array $payload = [],
        array $approvers = [],
    ): FlowApprovalRecord {
        $model = $this->newModel();
        // Approver references (type + id) are not payload: never redacted.
        $model->forceFill(['approvers' => $approvers === [] ? null : $approvers]);
        $model->forceFill($this->redact([
            'expires_at' => $expiresAt,
            'id' => $id,
            'payload' => $payload === [] ? null : $payload,
            'run_id' => $runId,
            'status' => FlowApprovalRecord::STATUS_PENDING,
            'step_name' => $stepName,
            'token_hash' => $tokenHash,
        ]))->save();

        return $model->refresh();
    }

    public function findPendingByTokenHash(string $tokenHash): ?FlowApprovalRecord
    {
        return $this->newModel()->newQuery()
            ->where(function ($query) use ($tokenHash): void {
                $query->where('token_hash', $tokenHash)
                    ->orWhere('previous_token_hash', $tokenHash);
            })
            ->where('status', FlowApprovalRecord::STATUS_PENDING)
            ->first();
    }

    public function findByTokenHash(string $tokenHash): ?FlowApprovalRecord
    {
        return $this->newModel()->newQuery()
            ->where(function ($query) use ($tokenHash): void {
                $query->where('token_hash', $tokenHash)
                    ->orWhere('previous_token_hash', $tokenHash);
            })
            ->first();
    }

    public function consumePending(
        string $tokenHash,
        string $status,
        array $actor = [],
        array $payload = [],
        ?DateTimeInterface $decidedAt = null,
    ): ?FlowApprovalRecord {
        if (! in_array($status, [FlowApprovalRecord::STATUS_APPROVED, FlowApprovalRecord::STATUS_REJECTED], true)) {
            throw new InvalidArgumentException(sprintf('Unsupported approval decision status [%s].', $status));
        }

        $now = $decidedAt ?? $this->newModel()->freshTimestamp();

        return $this->updatePending($tokenHash, [
            'actor' => $actor === [] ? null : $actor,
            'consumed_at' => $now,
            'decided_at' => $now,
            'payload' => $payload === [] ? null : $payload,
            'status' => $status,
        ]);
    }

    public function consumePendingForRunStatus(
        string $tokenHash,
        string $status,
        string $runStatus,
        array $actor = [],
        array $payload = [],
        ?DateTimeInterface $decidedAt = null,
    ): ?FlowApprovalRecord {
        if (! in_array($status, [FlowApprovalRecord::STATUS_APPROVED, FlowApprovalRecord::STATUS_REJECTED], true)) {
            throw new InvalidArgumentException(sprintf('Unsupported approval decision status [%s].', $status));
        }

        $now = $decidedAt ?? $this->newModel()->freshTimestamp();

        return $this->updatePending($tokenHash, [
            'actor' => $actor === [] ? null : $actor,
            'consumed_at' => $now,
            'decided_at' => $now,
            'payload' => $payload === [] ? null : $payload,
            'status' => $status,
        ], $runStatus);
    }

    public function expirePending(string $tokenHash, DateTimeInterface $decidedAt): ?FlowApprovalRecord
    {
        return $this->updatePending($tokenHash, [
            'decided_at' => $decidedAt,
            'status' => FlowApprovalRecord::STATUS_EXPIRED,
        ]);
    }

    public function expirePendingForRun(string $runId, DateTimeInterface $decidedAt): int
    {
        // Bulk CAS on status: only rows STILL pending flip to expired, so a
        // concurrently-decided approval (already approved/rejected/expired) is
        // left intact. No payload/actor is written, so no redaction is needed.
        return $this->newModel()->newQuery()
            ->where('run_id', $runId)
            ->where('status', FlowApprovalRecord::STATUS_PENDING)
            ->update([
                'decided_at' => $decidedAt,
                'status' => FlowApprovalRecord::STATUS_EXPIRED,
                // A query-builder bulk update does NOT auto-touch updated_at,
                // so align it with decided_at explicitly — matching how the
                // single-row expirePending() (via updatePending) keeps them
                // consistent for ordering/diagnostics.
                'updated_at' => $decidedAt,
            ]);
    }

    public function reissuePendingTokenForStep(
        string $runId,
        string $stepName,
        string $tokenHash,
        DateTimeInterface $expiresAt,
        DateTimeInterface $issuedAt,
    ): ?FlowApprovalRecord {
        $pending = $this->newModel()->newQuery()
            ->where('run_id', $runId)
            ->where('step_name', $stepName)
            ->where('status', FlowApprovalRecord::STATUS_PENDING)
            ->whereNull('previous_token_hash')
            ->where('expires_at', '>', $issuedAt)
            ->latest('created_at')
            ->first();

        if (! ($pending instanceof FlowApprovalRecord)) {
            return null;
        }

        $model = $this->newModel();
        $model->forceFill($this->redact([
            'expires_at' => $expiresAt,
            'previous_token_hash' => $pending->token_hash,
            'token_hash' => $tokenHash,
            'updated_at' => $issuedAt,
        ]));

        $updated = $this->newModel()->newQuery()
            ->whereKey($pending->id)
            ->where('status', FlowApprovalRecord::STATUS_PENDING)
            ->whereNull('previous_token_hash')
            ->where('expires_at', '>', $issuedAt)
            ->update($model->getAttributes());

        if ($updated !== 1) {
            return null;
        }

        return $this->newModel()->newQuery()
            ->whereKey($pending->id)
            ->first();
    }

    /**
     * @param  array<string, mixed>  $attributes
     */
    private function updatePending(string $tokenHash, array $attributes, ?string $requiredRunStatus = null): ?FlowApprovalRecord
    {
        $model = $this->newModel();
        $attributes['updated_at'] = $attributes['decided_at'] ?? $model->freshTimestamp();
        $model->forceFill($this->redact($attributes));

        $query = $this->newModel()->newQuery()
            ->where(function ($query) use ($tokenHash): void {
                $query->where('token_hash', $tokenHash)
                    ->orWhere('previous_token_hash', $tokenHash);
            })
            ->where('status', FlowApprovalRecord::STATUS_PENDING);

        if (in_array($attributes['status'] ?? null, [FlowApprovalRecord::STATUS_APPROVED, FlowApprovalRecord::STATUS_REJECTED], true)) {
            $query->where('expires_at', '>', $attributes['decided_at']);
        }

        if ($requiredRunStatus !== null) {
            $approvalTable = $model->getTable();
            $runTable = (new FlowRunRecord)->getTable();

            $query->whereExists(function ($query) use ($approvalTable, $runTable, $requiredRunStatus): void {
                $query->selectRaw('1')
                    ->from($runTable)
                    ->whereColumn($runTable.'.id', $approvalTable.'.run_id')
                    ->where($runTable.'.status', $requiredRunStatus);
            });
        }

        $updated = $query->update($model->getAttributes());

        if ($updated !== 1) {
            return null;
        }

        return $this->newModel()->newQuery()
            ->where(function ($query) use ($tokenHash): void {
                $query->where('token_hash', $tokenHash)
                    ->orWhere('previous_token_hash', $tokenHash);
            })
            ->first();
    }

    private function newModel(): FlowApprovalRecord
    {
        return (new FlowApprovalRecord)->setConnection($this->connection);
    }

    /**
     * @param  array<string, mixed>  $attributes
     * @return array<string, mixed>
     */
    private function redact(array $attributes): array
    {
        return PersistencePayloadRedaction::redactFields(
            $this->redactor,
            $attributes,
            PersistencePayloadRedaction::APPROVAL_JSON_FIELDS,
        );
    }
}
