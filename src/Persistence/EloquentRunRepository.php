<?php

declare(strict_types=1);

namespace Padosoft\LaravelFlow\Persistence;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\Schema;
use Padosoft\LaravelFlow\Contracts\ConditionalRunRepository;
use Padosoft\LaravelFlow\Contracts\PayloadRedactor;
use Padosoft\LaravelFlow\Contracts\RunRepository;
use Padosoft\LaravelFlow\Contracts\SystemRunLookup;
use Padosoft\LaravelFlow\Contracts\TenantStamp;
use Padosoft\LaravelFlow\Embedded\NullTenantStamp;
use Padosoft\LaravelFlow\Embedded\TenantColumnGuard;
use Padosoft\LaravelFlow\Models\FlowRunRecord;
use RuntimeException;

/**
 * @internal
 */
final class EloquentRunRepository implements ConditionalRunRepository, RunRepository, SystemRunLookup
{
    /**
     * @var list<string>
     */
    private const UPDATABLE_COLUMNS = [
        'business_impact',
        'compensated',
        'compensation_status',
        'duration_ms',
        'failed_step',
        'finished_at',
        'nodes_completed',
        'nodes_failed',
        'output',
        'status',
    ];

    private ?bool $hasTenantColumn = null;

    public function __construct(
        private readonly ?string $connection,
        private readonly PayloadRedactor $redactor,
        private readonly TenantStamp $tenant = new NullTenantStamp,
        private readonly bool $embedded = false,
        private readonly ?string $systemConnection = null,
    ) {}

    public function create(array $attributes): FlowRunRecord
    {
        $model = $this->newModel();
        $model->forceFill($this->stamp($this->redact($attributes)))->save();

        return $model->refresh();
    }

    public function update(string $runId, array $attributes): FlowRunRecord
    {
        $model = $this->find($runId);

        if (! ($model instanceof FlowRunRecord)) {
            throw new RuntimeException(sprintf('Flow run [%s] was not found.', $runId));
        }

        $model->forceFill($this->redact($this->onlyUpdatable($attributes)))->save();

        return $model->refresh();
    }

    public function updateWhereStatus(string $runId, string $expectedStatus, array $attributes): ?FlowRunRecord
    {
        $attributes = $this->redact($this->onlyUpdatable($attributes));

        if ($attributes === []) {
            return $this->newModel()->newQuery()
                ->where('id', $runId)
                ->where('status', $expectedStatus)
                ->first();
        }

        $model = $this->newModel();
        $attributes['updated_at'] = $model->freshTimestamp();
        $model->forceFill($attributes);

        $updated = $model->newQuery()
            ->where('id', $runId)
            ->where('status', $expectedStatus)
            ->update($model->getAttributes());

        if ($updated !== 1) {
            return null;
        }

        return $this->find($runId);
    }

    public function find(string $runId): ?FlowRunRecord
    {
        $query = $this->newModel()->newQuery()->where('id', $runId);
        $this->scopeTenant($query);

        return $query->first();
    }

    public function findForSystem(string $runId): ?FlowRunRecord
    {
        $connection = $this->systemConnection ?? $this->connection;

        return (new FlowRunRecord)->setConnection($connection)->newQuery()->where('id', $runId)->first();
    }

    public function findByIdempotencyKey(string $idempotencyKey): ?FlowRunRecord
    {
        $query = $this->newModel()->newQuery()
            ->where('idempotency_key', $idempotencyKey);
        $this->scopeTenant($query);

        return $query->first();
    }

    private function newModel(): FlowRunRecord
    {
        return (new FlowRunRecord)->setConnection($this->connection);
    }

    /**
     * @param  array<string, mixed>  $attributes
     * @return array<string, mixed>
     */
    private function stamp(array $attributes): array
    {
        TenantColumnGuard::require($this->embedded, $this->tenantColumnExists(), 'flow_runs', $this->tenant->tenantKey());

        if (! $this->embedded) {
            return $attributes;
        }

        $tenantId = $this->tenant->tenantId();

        if ($tenantId !== null) {
            $attributes[$this->tenant->tenantKey()] = $tenantId;
        }

        return $attributes;
    }

    /**
     * @param  Builder<FlowRunRecord>  $query
     */
    private function scopeTenant(mixed $query): void
    {
        TenantColumnGuard::require($this->embedded, $this->tenantColumnExists(), 'flow_runs', $this->tenant->tenantKey());

        if (! $this->embedded) {
            return;
        }

        $tenantId = $this->tenant->tenantId();

        if ($tenantId === null) {
            $query->whereRaw('1 = 0');

            return;
        }

        $query->where($this->tenant->tenantKey(), $tenantId);
    }

    private function tenantColumnExists(): bool
    {
        return $this->hasTenantColumn ??= Schema::connection($this->connection)->hasColumn('flow_runs', $this->tenant->tenantKey());
    }

    /**
     * @param  array<string, mixed>  $attributes
     * @return array<string, mixed>
     */
    private function onlyUpdatable(array $attributes): array
    {
        return array_intersect_key($attributes, array_flip(self::UPDATABLE_COLUMNS));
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
            PersistencePayloadRedaction::RUN_JSON_FIELDS,
        );
    }
}
