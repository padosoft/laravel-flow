<?php

declare(strict_types=1);

namespace Padosoft\LaravelFlow\Persistence;

use Illuminate\Support\Facades\DB;
use Padosoft\LaravelFlow\Contracts\AuditRepository;
use Padosoft\LaravelFlow\Contracts\FlowStore;
use Padosoft\LaravelFlow\Contracts\LockableFlowStore;
use Padosoft\LaravelFlow\Contracts\PayloadRedactor;
use Padosoft\LaravelFlow\Contracts\RedactorAwareFlowStore;
use Padosoft\LaravelFlow\Contracts\RunNodeRepository;
use Padosoft\LaravelFlow\Contracts\RunRepository;
use Padosoft\LaravelFlow\Contracts\TenantStamp;
use Padosoft\LaravelFlow\Embedded\NullTenantStamp;

/**
 * @internal
 */
final class EloquentFlowStore implements FlowStore, LockableFlowStore, RedactorAwareFlowStore
{
    // Built once per store: the run-node repository memoises its schema probes
    // (`hasColumn`), and a fresh instance per runNodes() call would repeat that
    // metadata query on every coordinator pass. The store is a container
    // singleton, so this makes the probe once-per-process.
    private ?EloquentRunNodeRepository $runNodes = null;

    public function __construct(
        private readonly ?string $connection,
        private readonly PayloadRedactor $redactor,
        private readonly bool $reentrant = false,
        private readonly ?TenantStamp $tenant = null,
    ) {}

    public function runs(): RunRepository
    {
        return new EloquentRunRepository($this->connection, $this->redactor, $this->tenant ?? new NullTenantStamp, $this->reentrant);
    }

    public function runNodes(): RunNodeRepository
    {
        return $this->runNodes ??= new EloquentRunNodeRepository($this->connection, $this->redactor, $this->tenant ?? new NullTenantStamp, $this->reentrant);
    }

    public function audit(): AuditRepository
    {
        return new EloquentAuditRepository($this->connection, $this->redactor, $this->tenant ?? new NullTenantStamp, $this->reentrant);
    }

    public function withPayloadRedactor(PayloadRedactor $redactor): FlowStore
    {
        return new self($this->connection, $redactor, $this->reentrant, $this->tenant);
    }

    public function connectionName(): ?string
    {
        return $this->connection;
    }

    public function lockRunForUpdate(string $runId): ?object
    {
        return DB::connection($this->connection)
            ->table('flow_runs')
            ->where('id', $runId)
            ->lockForUpdate()
            ->first();
    }

    public function transaction(callable $callback): mixed
    {
        $connection = DB::connection($this->connection);

        // Embedded and owned modes both use the connection transaction API.
        // When the host already opened a transaction, Laravel creates a
        // savepoint: Flow still does not commit the host transaction, and a
        // failed node unit of work can roll back without leaving partial
        // domain writes for the host to commit.
        return $connection->transaction(
            static fn (mixed $_connection): mixed => $callback(),
        );
    }
}
