<?php

declare(strict_types=1);

namespace Padosoft\LaravelFlow\Persistence;

use DateTimeInterface;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Support\Facades\Schema;
use Padosoft\LaravelFlow\Contracts\AuditRepository;
use Padosoft\LaravelFlow\Contracts\PayloadRedactor;
use Padosoft\LaravelFlow\Contracts\TenantStamp;
use Padosoft\LaravelFlow\Embedded\NullTenantStamp;
use Padosoft\LaravelFlow\Embedded\TenantColumnGuard;
use Padosoft\LaravelFlow\Models\FlowAuditRecord;

/**
 * @internal
 */
final class EloquentAuditRepository implements AuditRepository
{
    private ?bool $hasTenantColumn = null;

    public function __construct(
        private readonly ?string $connection,
        private readonly PayloadRedactor $redactor,
        private readonly TenantStamp $tenant = new NullTenantStamp,
        private readonly bool $embedded = false,
    ) {}

    public function append(
        string $runId,
        string $event,
        array $payload = [],
        ?string $stepName = null,
        ?array $businessImpact = null,
        ?DateTimeInterface $occurredAt = null,
    ): FlowAuditRecord {
        $model = $this->newModel();
        $now = $model->freshTimestamp();
        $redactor = null;
        $redact = function (array $payload) use (&$redactor): array {
            $redactor ??= PayloadRedactorResolution::current($this->redactor);

            return $redactor->redact($payload);
        };

        $row = [
            'business_impact' => $businessImpact === null || $businessImpact === [] ? $businessImpact : $redact($businessImpact),
            'created_at' => $now,
            'event' => $event,
            'occurred_at' => $occurredAt ?? $now,
            'payload' => $payload === [] ? [] : $redact($payload),
            'run_id' => $runId,
            'step_name' => $stepName,
        ];

        TenantColumnGuard::require($this->embedded, $this->tenantColumnExists(), 'flow_audit', $this->tenant->tenantKey());

        if ($this->embedded && $this->tenant->tenantId() !== null) {
            $row[$this->tenant->tenantKey()] = $this->tenant->tenantId();
        }

        $model->forceFill($row)->save();

        return $model->refresh();
    }

    public function forRun(string $runId): Collection
    {
        $query = $this->newModel()->newQuery()->where('run_id', $runId);

        TenantColumnGuard::require($this->embedded, $this->tenantColumnExists(), 'flow_audit', $this->tenant->tenantKey());

        if ($this->embedded) {
            $tenantId = $this->tenant->tenantId();
            $tenantId === null ? $query->whereRaw('1 = 0') : $query->where($this->tenant->tenantKey(), $tenantId);
        }

        $query->orderBy('id');

        return $query->get();
    }

    private function newModel(): FlowAuditRecord
    {
        return (new FlowAuditRecord)->setConnection($this->connection);
    }

    private function tenantColumnExists(): bool
    {
        return $this->hasTenantColumn ??= Schema::connection($this->connection)->hasColumn('flow_audit', $this->tenant->tenantKey());
    }
}
