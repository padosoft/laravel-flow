<?php

declare(strict_types=1);

namespace Padosoft\LaravelFlow\Persistence;

use DateTimeInterface;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\Schema;
use InvalidArgumentException;
use Padosoft\LaravelFlow\Contracts\OutboxRepository;
use Padosoft\LaravelFlow\Contracts\PayloadRedactor;
use Padosoft\LaravelFlow\Contracts\TenantStamp;
use Padosoft\LaravelFlow\Embedded\NullTenantStamp;
use Padosoft\LaravelFlow\Embedded\TenantColumnGuard;
use Padosoft\LaravelFlow\Models\FlowWebhookOutboxRecord;

/**
 * @internal
 */
final class EloquentWebhookOutboxRepository implements OutboxRepository
{
    public const STATUS_PENDING = 'pending';

    public const STATUS_DELIVERING = 'delivering';

    public const STATUS_DELIVERED = 'delivered';

    public const STATUS_FAILED = 'failed';

    private ?bool $hasLeaseEpochColumn = null;

    private ?bool $hasTenantColumn = null;

    public function __construct(
        private readonly ?string $connection,
        private readonly ?PayloadRedactor $redactor = null,
        private readonly TenantStamp $tenant = new NullTenantStamp,
        private readonly bool $embedded = false,
    ) {}

    /**
     * @param  array<string, mixed>  $payload
     */
    public function createPending(
        string $event,
        ?string $runId,
        ?string $approvalId,
        array $payload,
        ?DateTimeInterface $availableAt = null,
        int $maxAttempts = 3,
        ?PayloadRedactor $redactor = null,
    ): FlowWebhookOutboxRecord {
        $model = $this->newModel();
        $row = [
            'approval_id' => $approvalId,
            'attempts' => 0,
            'available_at' => $availableAt ?? $model->freshTimestamp(),
            'event' => $event,
            'max_attempts' => max(1, $maxAttempts),
            'payload' => $payload === [] ? null : $payload,
            'run_id' => $runId,
            'status' => FlowWebhookOutboxRecord::STATUS_PENDING,
        ];

        if ($this->leaseEpochColumnExists()) {
            $row['lease_epoch'] = 0;
        }

        TenantColumnGuard::require($this->embedded, $this->tenantColumnExists(), 'flow_webhook_outbox', $this->tenant->tenantKey());

        if ($this->embedded && $this->tenant->tenantId() !== null) {
            $row[$this->tenant->tenantKey()] = $this->tenant->tenantId();
        }

        $model->forceFill($this->redact($row, $redactor ?? $this->redactor))->save();

        return $model->refresh();
    }

    public function claimNextPending(DateTimeInterface $now, int $deliveryTimeoutSeconds = 0): ?FlowWebhookOutboxRecord
    {
        $query = $this->newQuery()
            ->where(function (Builder $query) use ($now): void {
                $query->where(function (Builder $query) use ($now): void {
                    $query->where('status', self::STATUS_PENDING)
                        ->where(fn (Builder $query) => $this->availableClause($query, $now, requireNotNullAvailableAt: false));
                });

                $query->orWhere(function (Builder $query) use ($now): void {
                    $query->where('status', self::STATUS_DELIVERING)
                        ->whereColumn('attempts', '<', 'max_attempts')
                        ->where('available_at', '<=', $now);
                });
            })
            ->whereColumn('attempts', '<', 'max_attempts')
            ->orderBy('id');

        /** @var FlowWebhookOutboxRecord|null $candidate */
        $candidate = $query->first();

        if (! ($candidate instanceof FlowWebhookOutboxRecord)) {
            return null;
        }

        $leaseOwner = bin2hex(random_bytes(16));
        $nextEpoch = ((int) ($candidate->lease_epoch ?? 0)) + 1;
        $leaseUntil = $this->nextLeaseAvailableAt($candidate->attempts + 1, $deliveryTimeoutSeconds);

        $claim = [
            'attempts' => $candidate->attempts + 1,
            'status' => self::STATUS_DELIVERING,
            'available_at' => $leaseUntil,
            'updated_at' => $this->newModel()->freshTimestamp(),
        ];

        if ($this->fencingEnabled()) {
            $claim['lease_epoch'] = $nextEpoch;
            $claim['lease_owner'] = $leaseOwner;
        }

        $claimQuery = $this->newQuery()
            ->where('id', $candidate->id)
            ->where('attempts', $candidate->attempts)
            ->whereColumn('attempts', '<', 'max_attempts')
            ->where(function (Builder $query) use ($now): void {
                $query->where(function (Builder $query) use ($now): void {
                    $query->where('status', self::STATUS_PENDING)
                        ->where(fn (Builder $query) => $this->availableClause($query, $now, requireNotNullAvailableAt: false));
                });

                $query->orWhere(function (Builder $query) use ($now): void {
                    $query->where('status', self::STATUS_DELIVERING)
                        ->where('available_at', '<=', $now);
                });
            });

        if ($this->fencingEnabled()) {
            $claimQuery->where(function (Builder $query) use ($candidate): void {
                $query->where('lease_epoch', $candidate->lease_epoch ?? 0)
                    ->orWhereNull('lease_epoch');
            });
        }

        $updated = $claimQuery->update($claim);

        if ($updated !== 1) {
            return null;
        }

        /** @var FlowWebhookOutboxRecord|null $record */
        $record = $this->newQuery()
            ->where('id', $candidate->id)
            ->first();

        return $record;
    }

    public function markDeliveryResult(
        object $record,
        string $status,
        int $attempts,
        DateTimeInterface $now,
        ?DateTimeInterface $nextAvailableAt = null,
        ?string $error = null,
    ): void {
        if (! $record instanceof FlowWebhookOutboxRecord) {
            throw new InvalidArgumentException('Eloquent webhook outbox completions require a FlowWebhookOutboxRecord.');
        }

        if (! in_array($status, [self::STATUS_DELIVERED, self::STATUS_FAILED, self::STATUS_PENDING], true)) {
            throw new InvalidArgumentException(sprintf('Unsupported webhook outbox status [%s].', $status));
        }

        $payload = [
            'attempts' => $attempts,
            'status' => $status,
            'updated_at' => $this->newModel()->freshTimestamp(),
            'available_at' => $nextAvailableAt,
            'last_error' => $error,
        ];

        if ($status === self::STATUS_DELIVERED) {
            $payload['delivered_at'] = $now;
            $payload['failed_at'] = null;
            $payload['available_at'] = null;
            $payload['last_error'] = null;
        } elseif ($status === self::STATUS_FAILED) {
            $payload['failed_at'] = $now;
        }

        $query = $this->newQuery()
            ->where('id', $record->id)
            ->where('status', self::STATUS_DELIVERING)
            ->where('attempts', $attempts);

        // Fencing is embedded-only. Owned mode keeps the 3.1 attempts compare
        // even when the additive lease columns exist, so a delivery that
        // finishes after the lease expires is still recorded.
        if ($this->fencingEnabled()) {
            $query->where('lease_epoch', (int) ($record->lease_epoch ?? 0));

            if (is_string($record->lease_owner ?? null) && $record->lease_owner !== '') {
                $query->where('lease_owner', $record->lease_owner);
            }

            if ($record->available_at !== null) {
                $query->where('available_at', $record->available_at);
            }

            $query->where('available_at', '>', $now);
        }

        $query->update($payload);
    }

    /**
     * Resets ONE failed outbox row back to `pending` so the existing delivery
     * path ({@see self::claimNextPending()}) re-attempts it. Resets `attempts`
     * to 0 too: a failed row is typically at `attempts == max_attempts`, which
     * the claim query's `attempts < max_attempts` guard would otherwise skip
     * forever. CAS on `status = failed` so an in-flight `delivering` lease or an
     * already-`delivered` row is never disturbed. Returns whether a row changed
     * (false for an unknown id or a non-failed row — nothing to redeliver).
     */
    public function redeliver(int $outboxId): bool
    {
        $now = $this->newModel()->freshTimestamp();

        $updated = $this->newQuery()
            ->where('id', $outboxId)
            ->where('status', self::STATUS_FAILED)
            ->update([
                'status' => self::STATUS_PENDING,
                'attempts' => 0,
                'available_at' => $now,
                'failed_at' => null,
                'last_error' => null,
                'updated_at' => $now,
            ]);

        return $updated === 1;
    }

    /**
     * @param  Builder<FlowWebhookOutboxRecord>  $query
     */
    private function availableClause(Builder $query, DateTimeInterface $now, bool $requireNotNullAvailableAt): void
    {
        if ($requireNotNullAvailableAt) {
            $query->whereNotNull('available_at')
                ->where('available_at', '<=', $now);

            return;
        }

        $query->whereNull('available_at')
            ->orWhere('available_at', '<=', $now);
    }

    private function nextLeaseAvailableAt(int $attempt, int $deliveryTimeoutSeconds = 0): DateTimeInterface
    {
        $attempt = max(1, $attempt);
        $seconds = 30 * (2 ** ($attempt - 1)) + max(0, $deliveryTimeoutSeconds);

        return $this->newModel()->freshTimestamp()->modify(sprintf('+%d seconds', $seconds));
    }

    private function newModel(): FlowWebhookOutboxRecord
    {
        return (new FlowWebhookOutboxRecord)->setConnection($this->connection);
    }

    private function fencingEnabled(): bool
    {
        return $this->embedded && $this->leaseEpochColumnExists();
    }

    private function leaseEpochColumnExists(): bool
    {
        return $this->hasLeaseEpochColumn ??= Schema::connection($this->connection)->hasColumn('flow_webhook_outbox', 'lease_epoch');
    }

    private function tenantColumnExists(): bool
    {
        return $this->hasTenantColumn ??= Schema::connection($this->connection)->hasColumn('flow_webhook_outbox', $this->tenant->tenantKey());
    }

    /**
     * @return Builder<FlowWebhookOutboxRecord>
     */
    private function newQuery(): Builder
    {
        return $this->newModel()->newQuery();
    }

    /**
     * @param  array<string, mixed>  $attributes
     * @return array<string, mixed>
     */
    private function redact(array $attributes, ?PayloadRedactor $redactor = null): array
    {
        if (! isset($attributes['payload']) || ! is_array($attributes['payload'])) {
            return $attributes;
        }

        if (! ($redactor instanceof PayloadRedactor)) {
            return $attributes;
        }

        $attributes['payload'] = $redactor->redact($attributes['payload']);

        return $attributes;
    }
}
