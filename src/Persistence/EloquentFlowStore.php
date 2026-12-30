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

        // Embedded mode: if the host already opened a transaction on THIS
        // connection, participate and leave the commit to the host. Owned
        // mode keeps Laravel's nested-transaction/savepoint behaviour so 3.1
        // stays byte-identical.
        if ($this->reentrant && $connection->transactionLevel() > 0) {
            return $callback();
        }

        return $connection->transaction(
            static fn (mixed $_connection): mixed => $callback(),
        );
    }
}
