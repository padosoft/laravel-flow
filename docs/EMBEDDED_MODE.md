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
5. A node that calls the network or a model implements `Node\DeclaresExternalEffects`. Flow closes the unit of work, runs the handler, then reopens a transaction and writes the node row.
6. `ExecutionContextResolver::restore()` must enter the tenant before any query. It must not hold a transaction across an external call.

## Host gates

In embedded mode `flow.approval` calls `HostApprovalGate::request()` and pauses on the returned id. Flow does not write a second decision in `flow_approvals`. The host writes the decision, then calls `Flow::resumeFromHostGate($runId, $nodeId, $payload, $approved)` inside the decision transaction.

`ApprovalGateResolver` chooses the gate from node config `approval_gate`, then from node type, then from a default. Two nodes of the same run may use different gates.

## Outbox and fencing

Bind `OutboxRepository` to the host publisher so the event is written in the change transaction.

If the Flow webhook relay stays in use, claim increments `lease_epoch` and records `lease_owner`. Completion is accepted only when epoch, owner, and lease expiry still match. The additive migration adds those columns; owned-store claim still compares `attempts`.

## Multi-tenant idempotency

When the host keeps the Flow tables, run the additive `org_id` migration and, for embedded mode only, `2026_12_30_000002_embedded_idempotency_per_tenant`. Idempotency is then unique per tenant. Jobs carry `run_id`, domain id, and tenant in the execution context. Re-running a job does not repeat a terminal node.

## Minimal host sketch

```php
final class ProcessStore implements LockableFlowStore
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

    // runs(), runNodes(), audit() map onto host tables.
}
```

See the docs site guide for the full host checklist.
