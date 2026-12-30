---
title: Embedded mode
description: Run laravel-flow inside a host that already owns process state, approvals, outbox, and tenant isolation.
---

# Embedded mode

Embedded mode is opt-in in 3.2. The default `persistence.mode` is `owned`, which keeps the 3.1 Eloquent store, tables, and bindings.

Use embedded mode when the host already stores the process, the approval decision, and the outbox event. Flow keeps graph execution, dry-run, saga order, control nodes, and AI nodes. The host implements the store so domain rows and node rows commit together.

## Configuration

```php
'persistence' => [
    'enabled' => true,
    'mode' => 'embedded',
    'tenant_key' => 'org_id',
],
'default_storage' => 'tenant',
'context_resolver' => App\Flow\HostContextResolver::class,
'approval' => [
    'gate_resolver' => App\Flow\HostApprovalGateResolver::class,
],
```

Point `default_storage` at the same connection as the domain. Do not open Flow transactions on a different connection.

## Contracts

| Contract | Host responsibility |
| --- | --- |
| `FlowStore` / `LockableFlowStore` | `transaction()` joins an open transaction on the store connection. `lockRunForUpdate()` locks the run row on that connection. |
| `RunRepository` / `RunNodeRepository` | Persist the run against the domain process id. Store input as a reference, or as a cache copy invalidated by digest. |
| `ApprovalRepository` / `HostApprovalGate` | `flow.approval` asks the host gate and pauses on the returned id. The host writes the decision. |
| `ApprovalGateResolver` | Choose the gate from node config `approval_gate`, then node type. Two nodes may use different gates. |
| `OutboxRepository` | Write the event in the change transaction. |
| `ExecutionContextResolver` | `restore()` enters the tenant before any query. |
| `TenantStamp` | Current tenant written on Flow rows when those tables stay in use. |

## Transaction rules

1. Same connection as the domain.
2. If the host already opened the transaction, Flow participates and does not commit.
3. If no transaction is open, Flow opens and closes one on the store connection.
4. A local node handler and the node row share one commit.
5. A node that calls the network or a model implements `DeclaresExternalEffects`: close, call, reopen, apply.
6. `restore()` must not hold a transaction across that external call.

## Pause and resume

```php
Flow::resumeFromHostGate($runId, $nodeId, ['decision' => 'approved'], approved: true);
```

Call this inside the host decision transaction. Flow does not write a second decision in `flow_approvals`.

## Outbox fencing

When the Flow webhook relay stays in use, claim increments `lease_epoch` and records `lease_owner`. Completion is accepted only when epoch, owner, and lease expiry still match.

## Tenant and idempotency

Jobs carry `run_id`, domain id, and tenant. Re-running a job does not repeat a terminal node. On the Flow tables, idempotency is unique per tenant after the embedded-only migration.

## Dry-run, saga, AI

Dry-run writes nothing. `GraphSaga` still orders compensation; host nodes apply the undo on host tables. Control nodes and `laravel-flow-ai` nodes run through the same `NodeExecutor`.

## Upgrade from 3.1

No action is required on the owned store. See the upgrade guide for the embedded checklist.
