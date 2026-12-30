<?php

declare(strict_types=1);

namespace Padosoft\LaravelFlow\Contracts;

use DateTimeInterface;

/**
 * Lifecycle webhook outbox. The default Eloquent implementation writes
 * `flow_webhook_outbox`. In embedded mode the host binds its own outbox
 * (for example Brandos `OutboxPublisher`) so the event is written in the
 * same transaction as the domain change.
 *
 * When the Flow relay stays in use, {@see self::claimNextPending()} takes a
 * lease and increments a fencing epoch; {@see self::markDeliveryResult()}
 * accepts the completion only when epoch, possession and lease expiry still
 * match the claim.
 *
 * @api
 */
interface OutboxRepository
{
    public const STATUS_PENDING = 'pending';

    public const STATUS_DELIVERING = 'delivering';

    public const STATUS_DELIVERED = 'delivered';

    public const STATUS_FAILED = 'failed';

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
    ): object;

    public function claimNextPending(DateTimeInterface $now, int $deliveryTimeoutSeconds = 0): ?object;

    public function markDeliveryResult(
        object $record,
        string $status,
        int $attempts,
        DateTimeInterface $now,
        ?DateTimeInterface $nextAvailableAt = null,
        ?string $error = null,
    ): void;

    public function redeliver(int $outboxId): bool;
}
