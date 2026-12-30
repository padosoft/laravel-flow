<?php

declare(strict_types=1);

namespace Padosoft\LaravelFlow\Tests\Fixtures\Embedded;

use DateTimeInterface;
use Illuminate\Support\Facades\DB;
use Padosoft\LaravelFlow\Contracts\OutboxRepository;
use Padosoft\LaravelFlow\Contracts\PayloadRedactor;

final class HostOutbox implements OutboxRepository
{
    public function createPending(
        string $event,
        ?string $runId,
        ?string $approvalId,
        array $payload,
        ?DateTimeInterface $availableAt = null,
        int $maxAttempts = 3,
        ?PayloadRedactor $redactor = null,
    ): object {
        $id = DB::table('host_outbox')->insertGetId([
            'event' => $event,
            'run_id' => $runId,
            'payload' => json_encode($payload),
        ]);

        return (object) ['id' => $id, 'event' => $event, 'run_id' => $runId];
    }

    public function claimNextPending(DateTimeInterface $now, int $deliveryTimeoutSeconds = 0): ?object
    {
        return null;
    }

    public function markDeliveryResult(
        object $record,
        string $status,
        int $attempts,
        DateTimeInterface $now,
        ?DateTimeInterface $nextAvailableAt = null,
        ?string $error = null,
    ): void {}

    public function redeliver(int $outboxId): bool
    {
        return false;
    }
}
