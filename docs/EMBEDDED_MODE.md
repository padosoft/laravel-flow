# Embedded mode (3.2)

Embedded mode is opt-in. The default remains the 3.1 owned store: same bindings, same `flow_*` tables, same public signatures.

Use embedded mode when the host already owns process state, approvals, outbox, and tenant isolation. Flow keeps the graph, dry-run, saga order, control nodes, and AI nodes. The host implements the store contracts so domain rows and node rows commit together.

## When to use it

- The host already has a process record, an approval gate, and an outbox.
- PostgreSQL row security requires the host to open the outermost transaction (`SET LOCAL`).
- A second copy of run state in `flow_runs` would be a second source of truth.

Stay on the owned store when Flow is the system of record for runs.

## Configuration

```php
'persistence' => [
    'enabled' => true,
    'mode' => 'embedded', // default: owned
    'tenant_key' => 'org_id',
],
'embedded' => [
    'system_connection' => 'flow_system', // BYPASSRLS role; required when FORCE RLS hides rows from the app role
],
'default_storage' => 'tenant', // same connection as the domain
'approval' => [
    'gate_resolver' => App\Flow\HostApprovalGateResolver::class,
],
'context_resolver' => App\Flow\HostContextResolver::class,
```

Bind `FlowStore`, `ApprovalRepository`, `OutboxRepository`, and `TenantStamp` when the host does not use the Flow tables.

## Transaction rules

1. Use the store connection, never a parallel default connection.
2. If the host already opened a transaction on that connection, `FlowStore::transaction()` participates and does not commit.
3. If no transaction is open, Flow opens and closes one on the store connection.
4. A node that only writes the host database runs in the same commit as the node row.
5. A node that calls the network or a model implements `Node\DeclaresExternalEffects`. Flow runs the handler with no open store transaction, then reopens a transaction and writes the node row. If the handler implements `Node\AppliesExternalResult`, `apply()` runs in that same reopened transaction.
6. Retry backoff and inline timer sleep run outside the node transaction.
7. If the host transaction is already open, Flow refuses a `DeclaresExternalEffects` node, a retry backoff greater than zero, and an inline timer sleep.
8. Node units go through `ManagesNodeTransactions` when the store implements it. A store that implements only `FlowStore` writes the last handler attempt and the node row inside one `FlowStore::transaction()`. That fallback refuses a retry wait and an inline timer sleep; those waits need `ManagesNodeTransactions`.
9. `ExecutionContextResolver::restore()` must enter the tenant before any query. It must not hold a transaction across an external call.

## Host gates

In embedded mode `flow.approval` calls `HostApprovalGate::request()` and pauses on the returned id. Flow does not write a second decision in `flow_approvals`. The host writes the decision, then calls `Flow::resumeFromHostGate($runId, $nodeId, $payload, $approved)` inside the decision transaction.

`ApprovalGateResolver` chooses the gate from node config `approval_gate`, then from node type, then from a default. Two nodes of the same run may use different gates.

## Outbox and fencing

Bind `OutboxRepository` to the host publisher so the event is written in the change transaction.

If the Flow webhook relay stays in use in embedded mode, claim increments `lease_epoch` and records `lease_owner`. Completion is accepted only when epoch, owner, and lease expiry still match. Owned mode keeps the 3.1 `attempts` compare even when those columns exist.

## Multi-tenant idempotency

When the host keeps the Flow tables, publish `php artisan vendor:publish --tag=laravel-flow-embedded-migrations` and migrate. That tag adds the configured `tenant_key` column and replaces the global idempotency unique with a per-tenant unique. The standard `laravel-flow-migrations` tag does not publish the idempotency change. If the tenant column is missing, embedded mode raises `PersistenceUnavailableException`. Jobs carry `run_id`, domain id, and tenant in the execution context. `flow:resume-due-timers` loads the run through `SystemRunLookup` so the sweeper can restore the tenant. A custom store in embedded mode must implement `SystemRunLookup`; otherwise the command fails. A custom run-node store that uses `flow.repeat` with a delay must implement `RepeatTimerRepository`; otherwise the delay fails instead of completing the node. Under PostgreSQL row security, configure `embedded.system_connection` with a dedicated role that has `BYPASSRLS`. Without that connection the command fails instead of reporting zero due timers. Re-running a job does not repeat a terminal node.

## Minimal host sketch

```php
final class ProcessStore implements LockableFlowStore, ManagesNodeTransactions
{
    public function connectionName(): ?string { return 'tenant'; }

    public function transaction(callable $callback): mixed
    {
        $connection = DB::connection('tenant');
        if ($connection->transactionLevel() > 0) {
            return $callback();
        }

        return $connection->transaction(fn () => $callback());
    }

    public function lockRunForUpdate(string $runId): ?object
    {
        return DB::connection('tenant')->table('processes')->where('id', $runId)->lockForUpdate()->first();
    }

    public function beginNodeTransaction(): void
    {
        DB::connection('tenant')->beginTransaction();
    }

    public function commitNodeTransaction(): void
    {
        DB::connection('tenant')->commit();
    }

    public function rollBackNodeTransaction(): void
    {
        DB::connection('tenant')->rollBack();
    }

    public function nodeTransactionLevel(): int
    {
        return DB::connection('tenant')->transactionLevel();
    }

    // runs(), runNodes(), audit() map onto host tables.
}
```

See the docs site guide for the full host checklist.
