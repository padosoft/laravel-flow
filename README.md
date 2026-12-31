# laravel-flow

[![Tests](https://github.com/padosoft/laravel-flow/actions/workflows/ci.yml/badge.svg)](https://github.com/padosoft/laravel-flow/actions/workflows/ci.yml)
[![Latest Version](https://img.shields.io/packagist/v/padosoft/laravel-flow.svg?style=flat-square)](https://packagist.org/packages/padosoft/laravel-flow)
[![PHP Version](https://img.shields.io/packagist/php-v/padosoft/laravel-flow.svg?style=flat-square)](https://packagist.org/packages/padosoft/laravel-flow)
[![Laravel Version](https://img.shields.io/badge/Laravel-13.x-red?style=flat-square&logo=laravel)](https://laravel.com)
[![License](https://img.shields.io/badge/license-Apache--2.0-blue.svg?style=flat-square)](LICENSE)
[![Total Downloads](https://img.shields.io/packagist/dt/padosoft/laravel-flow.svg?style=flat-square)](https://packagist.org/packages/padosoft/laravel-flow)

![Laravel Flow banner](resources/laravel-flow-banner.png)

> **DX-first workflow / saga / compensation engine for Laravel — with native dry-run, configurable compensation strategies, business-impact projection, opt-in persistence, and audit events. Built for Laravel teams that need dry-run, compensation, and persisted run telemetry inside the app they already operate.**

Official documentation: [https://doc.laravel-flow.padosoft.com](https://doc.laravel-flow.padosoft.com)

`laravel-flow` is the third deliverable of the [Padosoft v4.0 cycle](https://github.com/lopadova/AskMyDocs) (W5). It is a community Apache-2.0 package, **standalone-agnostic** (zero references to AskMyDocs / sister packages), and ships with the Padosoft AI vibe-coding pack so you can extend it with Claude Code or GitHub Copilot in minutes — not days.

```php
use Padosoft\LaravelFlow\Facades\Flow;

Flow::define('promotion.create')
    ->withInput(['brand', 'discount_pct', 'starts_at', 'ends_at'])
    ->step('validate', ValidatePromotionInput::class)
    ->step('simulate', SimulatePromotionImpact::class)
        ->withDryRun(true)
    ->step('persist', PersistPromotion::class)
        ->compensateWith(ReversePromotion::class)
    ->register();

$run    = Flow::execute('promotion.create', $input);   // real execution
$dryRun = Flow::dryRun ('promotion.create', $input);   // simulate, no writes
```

---

## Table of contents

- [Why this package](#why-this-package)
- [Design rationale](#design-rationale)
- [Features at a glance](#features-at-a-glance)
- [Embedded mode](#embedded-mode)
- [Web admin UI](#web-admin-ui)
- [Comparison vs alternatives](#comparison-vs-alternatives)
- [Installation](#installation)
- [Quick start](#quick-start)
- [Usage examples](#usage-examples)
- [Configuration reference](#configuration-reference)
- [Architecture](#architecture)
- [AI vibe-coding pack](#ai-vibe-coding-pack)
- [Testing — Default + Live](#testing--default--live)
- [Roadmap](#roadmap)
- [Contributing](#contributing)
- [Security](#security)
- [License](#license)

---

## Why this package

Laravel applications routinely need to orchestrate **multi-step business workflows** that mix:

- **Validations** (some safe to skip, some load-bearing).
- **Simulations** (project the impact of an operation without writing).
- **Manual sign-off checkpoints** (v0.3 approval gates can now pause, resume, or reject persisted runs; CLI approvals and signed webhook outbox delivery are available).
- **Side-effecting writes** (DB rows, queue jobs, vendor API calls).
- **Compensation chains** (when step N fails, undo step N-1 ... step 1).
- **Audit trails** (regulators want to see *who did what, when, with which inputs, in which order*).

The Laravel ecosystem has plenty of tools for *some* of these — `Bus::chain()` for sequence, jobs for async, `transaction()` for atomicity — but none of them ship with **native dry-run**, **reverse-order saga compensation**, and **a single fluent surface** that a junior dev can read in 30 seconds.

`laravel-flow` is that surface.

It is **deliberately small**. v0.1 is in-memory, synchronous, container-resolved. The current v0.2 foundation adds opt-in DB persistence for runs, steps, and audit rows plus queued dispatch, guarded retry metadata, database queue coverage, terminal-run replay, and opt-in parallel compensation for independent compensators. v0.3 has the approval pause primitive, hashed one-time approval-token issuance, persisted `Flow::resume()` / `Flow::reject()` APIs, CLI approvals, and signed webhook outbox delivery. The current v1.0 macro ships the package-side **dashboard contracts** (`FlowDashboardReadModel` read service, `DashboardActionAuthorizer` authorization hook with `DenyAllAuthorizer` default) so a separate companion app (`padosoft-laravel-flow-dashboard`, see [`docs/DASHBOARD_APP_SPEC.md`](docs/DASHBOARD_APP_SPEC.md)) can build the operator UI on a stable headless surface.

---

## Design rationale

Five non-negotiable choices that drove the API:

### 1. Dry-run is a first-class flag, not a convention

Every handler can declare `->withDryRun(true)`. When the engine runs in dry mode, it **invokes** dry-run-aware steps (so they can project impact) and **skips** the others, returning `dry_run_skipped` markers. There is no separate "preview" code path to maintain.

### 2. Compensation walks backwards by default

Saga semantics: when step N fails, the engine walks the previously-completed steps from N-1 back to 1, calling each registered `FlowCompensator`. There is no "compensate forward" or "best-effort cleanup" mode — predictable rollback every time.

When all compensators for a flow are independent and idempotent, set `compensation_strategy=parallel` to batch completed compensators through Laravel Concurrency. Reverse order stays the default because many saga rollbacks depend on undoing the newest side effect first. If the engine is constructed with an isolated/non-global container, or the configured Concurrency driver cannot run, parallel strategy falls back to in-process compensation through the injected container.

### 3. Handlers and compensators are container-resolved classes

`step('persist', PersistPromotion::class)` not `step('persist', fn () => ...)`. Closures don't survive serialization (queued workers in v0.2), don't get DI, and don't surface in stack traces. Class-based handlers cost one extra file and pay back tenfold in observability.

### 4. The audit trail is event-driven

When `audit_trail_enabled` is enabled, normal-case step and compensation transitions dispatch the matching Laravel event, such as `FlowStepStarted`, `FlowStepCompleted`, `FlowStepFailed`, or `FlowCompensated`. When persistence is enabled, step events are dispatched only after the matching audit append succeeds, and compensation events are skipped if their audit append fails. The host application subscribes once and routes those events to the logger, DB, or metrics backend it already runs. Persisted `flow_audit` rows are written only for non-dry-run executions when both persistence and `audit_trail_enabled` are enabled. Dry-runs never write run, step, or audit rows.

### 5. Standalone-agnostic — zero AskMyDocs symbols

`laravel-flow` is a **community** package. It is not coupled to AskMyDocs, the sister patent-box-tracker, or any other Padosoft project. An architecture test enforces this on every CI run by walking `src/` with `RecursiveDirectoryIterator` and asserting forbidden substrings never appear.

---

## Features at a glance

- **Fluent definition builder** — `Flow::define($name)->withInput([...])->step(...)->register()`.
- **Native dry-run** — `Flow::dryRun($name, $input)` simulates without persisting; supporting handlers project impact, others self-skip.
- **Configurable saga compensation** — `compensateWith(Compensator::class)` per step; default reverse-order rollback, plus opt-in `parallel` batching for independent compensators.
- **Audit events and persisted audit rows** — normal-case transitions dispatch matching `FlowStep*` / `FlowCompensated` events when `audit_trail_enabled=true`; persisted `flow_audit` rows are written only for non-dry-run executions with both `persistence.enabled=true` and `audit_trail_enabled=true`, and those rows are append-only during normal runtime but retention-prunable with `flow:prune`.
- **Business-impact projection** — handlers return `businessImpact: [...]` alongside output, surfaced on every step result.
- **Opt-in persisted execution** — `flow_runs`, `flow_run_nodes`, and `flow_audit` migrations, Eloquent repositories, immutable run identity updates, correlation/idempotency keys, transaction-scoped node transitions, atomic node upserts, compensate-first runtime-abort recovery, sanitized listener/error storage, clock-aware audit timestamps, redacted JSON payload storage, and retention pruning.
- **Queued dispatch foundation** — `Flow::dispatch($name, $input, $options)` validates the flow and queues an after-commit `RunFlowJob` with a per-dispatch cache lock plus guarded Laravel-native tries/backoff metadata; sync and database queue paths have package coverage.
- **Content-hash node result cache** — `#[Cacheable(ttl: ...)]` marks a graph node whose output is served from `flow_node_cache` on a content-hash hit of (node type, resolved inputs, node config), skipping the handler; the hash sorts dict keys but preserves list order (fan-in inputs are ordered), cache writes pass through the same payload redactor as every other table and are skipped entirely when redaction would alter the value (so a hit never diverges from a fresh run), and the cache is inert on dry-run / when persistence is off.
- **Graph saga compensation** — when a graph run fails, only completed nodes roll back; the default `reverse-order` strategy guarantees reverse-topological order (a downstream node undoes its side effects before anything it depended on), while the opt-in `parallel` strategy batches compensators concurrently and trades that ordering guarantee for throughput (same contract as v1 parallel compensation). A node opts in by implementing `CompensatableNode`, a compiled v1 step reuses its `compensateWith()` compensator (with the graph-adapter context: `stepOutputs` is empty, as during adapted execution), and the graph-level aggregate compensator always runs last. The run flips to `compensated` only when every intended compensator succeeded, a partial rollback keeps the failure state with `compensation_status='failed'`, and a throwing compensator never aborts the remaining rollback.
- **DAG dry-run plan + cost estimate** — `DryRunPlanner::plan($graph)` statically computes the execution plan as Kahn waves (wave 0 = roots, wave N = nodes whose predecessors all ran earlier — what could run concurrently) plus a cost estimate summed from per-node `#[Cost(estimate: ['tokens' => 1200, 'cents' => 3])]` hints (free-form numeric dimensions, advertised in the node catalog). Executes no handler, writes zero rows across every persistence table; the plan is optimistic (runtime self-skips are not predicted) and a node without a hint simply contributes no cost.
- **Approval gate node on graphs** — the built-in `flow.approval` node pauses a graph run exactly like v1's `approvalGate()` step (same hash-only one-time token, same `Flow::resume()`/`Flow::reject()` API — engine detection is automatic). On approval the paused node resolves to `succeeded` with the decision payload as its output and the queued coordinator re-advances the graph (a further approval gate, fan-out, or failure all behave exactly as in a normal queued run); on reject the node resolves to `failed`, which automatically triggers `GraphSaga` compensation of completed upstream nodes — no new code path, it composes with the existing saga. `GraphRunner::run()`'s result exposes the plain issued token the same way v1's `FlowRun` does.
- **Per-port branching** — `NodeResult::branch($outputs, $activePorts)` lets a node activate only some of its output ports (a condition/switch node). A wire from an inactive port is dead: a node whose every incoming wire is dead is **skipped** (recorded `skipped`, never run), so is everything that depended only on it (in the same readiness pass), and the run still finishes `succeeded`. A node with at least one live incoming wire still runs with the dead input absent, so join branches with `flow.merge` or optional ports. Strictly opt-in — a node that merely omits an optional output is not branching, and a graph with no branching node behaves exactly as before. Needs the additive `flow_run_nodes.active_ports` migration only once a graph branches. See the [Branching guide](https://doc.laravel-flow.padosoft.com/guides/branching).
- **Timers (engine-resumed timed pause)** — `NodeResult::pausedUntil($resumeAt, $outputs)` pauses a node until a point in time and lets the engine resume it. On a queued run the node is stored `paused` with `resume_at` and a delayed job completes it (the worker never sleeps; long waits hop across jobs); on a synchronous run the executor sleeps inline up to `executor.max_inline_delay_seconds` and otherwise fails the node with an actionable message; a dry run never waits. Resuming never re-runs the handler and never issues an approval token. `php artisan flow:resume-due-timers` is the idempotent safety net for a lost job or a queue driver that cannot delay (schedule it every minute). Needs the additive `flow_run_nodes.resume_at` migration only once a graph uses a timer. See the [Timers guide](https://doc.laravel-flow.padosoft.com/operations/timers).
- **Opt-in graph run/node broadcasting** — `laravel-flow.broadcasting.enabled` streams graph node transitions and an aggregate run-progress snapshot on a private, per-run channel (`{prefix}.run.{runId}`), Reverb/Pusher/etc.-compatible via whatever broadcast driver the host app already configures. The package only emits — it ships no channel authorization callback (the host app's `routes/channels.php` decides who may subscribe) and has zero broadcast dispatches when disabled (the default). Decoupled from `persistence.enabled` (broadcasting works even with persistence off); a dry run always stays silent.
- **Declarative trigger sources** — the companion [`padosoft/laravel-flow-connect`](https://github.com/padosoft/laravel-flow-connect) package starts a run from a `ScheduleTrigger` (cron entry registered with Laravel's own Scheduler), an `EventTrigger` (a host Laravel event maps to a run input; a mapping/registration failure is skipped and logged — it never causes a fatal error and never lets an exception escape into the host's own event-dispatch call stack), or an inbound signed `WebhookTrigger` (HMAC-SHA256 over `timestamp.body` + a timestamp-window replay guard, mirroring this package's own outbound webhook delivery scheme). All three implement one shared `Padosoft\LaravelFlow\Contracts\FlowTrigger` (`@api`) contract that lives in this core package, so a third-party trigger source can implement it too.
- **Provenance / taint analysis** — a node port declares where its authority comes from: an output is `PortProvenance::Untrusted` (a model completion, a fetched page, an ingested mail body), `Derived` (the default — untrusted in, untrusted out), or `Trusted` (an explicit, accountable sanitization claim), and an input can declare `requiresTrusted: true` to refuse untrusted data outright. `GraphValidator` then **rejects the graph at publish time** if any path lets untrusted data reach such a port, and the error names the whole route — `llm.text -> summarise.out -> shell.command` — because the fix is almost never at the sink. Because a graph's wiring is stored data that nothing rewires at run time, this analysis is *complete*: "a model completion can reach this shell command" is a fact about the definition, catchable before a run rather than discovered in an incident. `php artisan flow:taint {name}` shows the map for a stored definition (and exits non-zero on violations, so it doubles as a CI gate for definitions stored before the analysis existed).
- **Forensic run bundles** — `php artisan flow:forensics {runId}` exports one run as a **self-contained, content-addressed** JSON document: the run, the graph snapshot the run itself stored, and every node in execution order with its inputs and outputs. `--verify` checks four things — the file has not been edited since export, the embedded graph matches the checksum the run recorded (not whatever is registered under that name today), the node sequence is coherent, and — the deterministic replay — **the recorded inputs follow from the recorded outputs** when the router is re-run over them, naming the node where the two stories first stop agreeing. It never executes a handler, so it is safe to point at a production incident, and it reports `unverifiable` as its own state rather than folding it into a pass: a redacted bundle can be perfectly un-tampered and still prove very little. Distinct from `flow:replay`, which re-executes.
- **Terminal-run replay** — `php artisan flow:replay {runId}` creates a new persisted run linked to the original via `replayed_from_run_id` and warns when the current registered definition drifted from stored step metadata.
- **Approval gate pause state** — `approvalGate($name)` adds a built-in dry-run-aware step that marks the run `paused`, emits/persists `FlowPaused`, and, when persistence is enabled, issues a pending approval record.
- **Persisted approval resume/reject API** — `Flow::resume($token, $payload, $actor)` consumes the pending token only while the run is still paused, marks the approval gate succeeded, reconstructs persisted context, and continues downstream steps under a per-run shared cache lock; retries skip downstream steps that already have persisted success rows. `Flow::reject($token, $payload, $actor)` fails the gate and compensates prior completed steps. Custom persistence backends opt into this API by binding their approval backend to `ApprovalRepository`, implementing `ApprovalDecisionRepository` on that approval backend, returning a `ConditionalRunRepository` from `FlowStore::runs()`, and applying the package payload redactor consistently for approval decision JSON.
- **Hashed approval-token foundation** — `ApprovalTokenManager` issues expiring one-time approval records, persists only SHA-256 token hashes, and consumes approve/reject decisions with redacted actor metadata; the plain token is available only from the returned run at issuance time, while event/audit payloads carry non-secret metadata.
- **Signed webhook outbox delivery** — lifecycle rows for `flow.completed`, `flow.failed`, `flow.paused`, and `flow.resumed` are persisted with attempt counts and retry scheduling; `php artisan flow:deliver-webhooks` signs every payload with an `X-Laravel-Flow-Signature` header and reschedules transient failures up to a configured retry limit.
- **Headless dashboard contracts** — `FlowDashboardReadModel` exposes paginated `listRuns`, `findRun`, `listApprovals`, `pendingApprovals`, `listWebhookOutbox`, and aggregated `kpis` returning immutable DTOs; `DashboardActionAuthorizer` is the host-app authorization hook with `DenyAllAuthorizer` registered as the deny-by-default binding (`AllowAllAuthorizer` ships as an explicit dev opt-in). The companion app spec is at [`docs/DASHBOARD_APP_SPEC.md`](docs/DASHBOARD_APP_SPEC.md).
- **Container-resolved handlers** — full DI, type hints, and stack traces.
- **Strict input validation** — `withInput(['a','b'])` throws `FlowInputException` if a key is missing.
- **Parallel compensation strategy** — `compensation_strategy=parallel` batches completed compensators through Laravel Concurrency when compensators are safe to run without reverse-order dependencies.
- **Testbench-friendly** — TestCase + stubs ready to copy.
- **🚀 AI vibe-coding pack included** — `.claude/` directory with skills, rules, agents, commands, and the Padosoft Copilot review loop pre-wired.
- **Embedded mode (3.2, opt-in)** — `persistence.mode=embedded` lets a host keep run state, approvals, and outbox on its own tables. Flow joins an already-open transaction on the store connection, commits a local node handler together with the node row, and pauses `flow.approval` on a host gate. The default `owned` mode is unchanged from 3.1. See [Embedded mode](#embedded-mode) and [`docs/EMBEDDED_MODE.md`](docs/EMBEDDED_MODE.md).
- **Repeat until (3.3)** — built-in `flow.repeat` runs a published child flow once per iteration until `until` matches, capped by required `maxIterations`. Each iteration is a child ledger row. Delays use durable timers. See [`docs/REPEAT.md`](docs/REPEAT.md).
- **PHP 8.5 × Laravel 13** on every CI run (3.0), PHPStan level 8 with no baseline.

---

## Visual editor and run inspector: Laravel Flow Studio

[`padosoft/laravel-flow-admin`](https://github.com/padosoft/laravel-flow-admin) 3.x (Laravel Flow Studio) (with the React package `@padosoft/flow-studio`) is the visual flow editor for `laravel-flow` 3.0: drag-and-drop graph editing, nested AND/OR condition builder, draft/publish with versions, dry-run, and a run timeline with retry and rerun of a single node. It is the 3.0 major of `padosoft/laravel-flow-admin` (2.x was the Blade + Alpine admin panel).

![Laravel Flow Studio](https://raw.githubusercontent.com/padosoft/laravel-flow-admin/main/docs/screenshots/studio.png)

---

## Comparison vs alternatives

Legend: `✅ YES` means the capability is first-class in the current product, `⚠️ PARTIAL` means it is possible but manual, narrower, or provided through a different model, and `❌ NO` means it is not available today.

| Feature | `laravel-flow` | Durable Workflow (Laravel) | Symfony Workflow | Temporal | AWS Step Functions |
| --- | --- | --- | --- | --- | --- |
| Native dry-run with no persistence writes | ✅ YES - first-class `Flow::dryRun()`; no run, step, audit, or compensator writes | ❌ NO - not documented as a first-class mode | ❌ NO - app must model preview behavior | ❌ NO - app must model simulation separately | ❌ NO - app must model simulation separately |
| Reverse-order saga compensation | ✅ YES - built-in per-step `compensateWith()` with default reverse-order rollback and opt-in `parallel` batching for independent compensators | ⚠️ PARTIAL - sagas/error handling are possible, but compensation policy is workflow-defined | ⚠️ PARTIAL - manual transition/state design | ⚠️ PARTIAL - compensation pattern via workflow code/SDKs | ⚠️ PARTIAL - manual cleanup states via `Catch` |
| Approval gate as a step type | ✅ YES - `approvalGate($name)` pauses and audits runs, issues hashed expiring token records, reissues a later paused gate token once when an older approved token retries, and per-run shared-lock-guarded `Flow::resume()` / `Flow::reject()` continue or compensate persisted runs; duplicate resumes return the current persisted `running` state instead of re-entering handlers; `flow:approve` and `flow:reject` CLI commands cover operator decisions | ⚠️ PARTIAL - model manually as a long-running workflow/activity | ⚠️ PARTIAL - guards can block transitions but are not resumable approval steps | ⚠️ PARTIAL - signals/await patterns, not Laravel step gates | ✅ YES - callback/task-token pattern |
| Signed webhook outbox delivery | ✅ YES - `flow_webhook_outbox` rows for `flow.paused/resumed/completed/failed` written inside engine transactions; `flow:deliver-webhooks` signs payloads with HMAC-SHA256 in an `X-Laravel-Flow-Signature: t=...,v1=...` header, leases pending/stale rows with attempts compare-and-set guard, and reschedules transient failures with exponential backoff up to a configured max | ❌ NO - not documented as built-in | ❌ NO - not part of the workflow component | ⚠️ PARTIAL - signed delivery via custom activities or external integration code, not first-class | ⚠️ PARTIAL - integrate with EventBridge/SNS/Lambda; signing is consumer-side |
| Headless dashboard contracts | ✅ YES - package-side `FlowDashboardReadModel` (paginated `listRuns`/`findRun`/`listApprovals`/`listWebhookOutbox`/`kpis` returning immutable DTOs) plus `DashboardActionAuthorizer` interface bound to `DenyAllAuthorizer` by default; companion app brief at `docs/DASHBOARD_APP_SPEC.md` keeps the package itself headless | ❌ NO - no read-model contract; consume Eloquent records directly | ❌ NO - app-defined, no read-model contract | ✅ YES - first-class Temporal Web UI plus gRPC/REST APIs (managed dashboard, not a Composer-path-repo headless contract) | ✅ YES - first-class AWS Console execution graph + history (managed dashboard, not a Composer-path-repo headless contract) |
| Web admin UI | ✅ YES - visual editor and run inspector [`padosoft/laravel-flow-admin`](https://github.com/padosoft/laravel-flow-admin) 3.x (Laravel Flow Studio) (React) for building flows, dry-runs, run timelines, retry and rerun | ⚠️ PARTIAL - optional Waterline UI, tied to that package's durable workflow model | ❌ NO - no bundled admin panel | ✅ YES - Temporal Web UI for workflow executions and history | ✅ YES - AWS Console for state-machine executions and history |
| `@api`/`@internal` source marking + contract-test pinning | ✅ YES - every public class is annotated `@api` (SemVer-covered) or `@internal` (implementation detail); `tests/Contract/PublicApiContractTest` pins class names, public methods, and constants so a follow-up patch cannot silently rename or remove the v1.0 surface | ❌ NO - no in-source visibility tags or contract-test pinning documented | ⚠️ PARTIAL - Symfony framework uses `@internal` annotations selectively; no companion contract-test pinning | ⚠️ PARTIAL - SDKs document stability but no Laravel-package-level contract test surface | ⚠️ PARTIAL - service-level API stability via AWS SLAs, not in-source per-class markers |
| Migration guides from competitors | ✅ YES - `docs/MIGRATION_DURABLE.md` (Temporal-style mapping with trade-off table), `docs/MIGRATION_SYMFONY.md` (state-machine to linear-flow mapping with event listener table), `docs/UPGRADE.md` (v0.1→v1.0 + SemVer policy) | ❌ NO - not shipped | ❌ NO - not shipped | ⚠️ PARTIAL - upgrade docs between Temporal versions exist; no migration-from-competitors docs | ❌ NO - AWS migration tooling targets services, not other workflow engines |
| Container-resolved PHP handlers | ✅ YES - handlers and compensators resolve through Laravel's container | ✅ YES - PHP workflow/activity classes | ✅ YES - Symfony services/listeners | ❌ NO - worker model is outside Laravel's container | ❌ NO - Lambda/service fanout |
| Audit trail and event hooks | ✅ YES - `FlowStep*` / `FlowCompensated` events plus optional `flow_audit` rows | ⚠️ PARTIAL - status tracking and Laravel event integration | ✅ YES - workflow events and optional audit trail | ✅ YES - managed workflow event history | ✅ YES - execution history plus CloudWatch/CloudTrail integrations |
| In-memory default with opt-in app DB persistence | ✅ YES - memory by default; DB runs/steps/audit only when enabled | ❌ NO - durable persistence is central to the engine | ⚠️ PARTIAL - marking store is app-defined | ❌ NO - dedicated Temporal service/cluster | ❌ NO - managed AWS service |
| Redacted JSON persistence | ✅ YES - configurable key redaction before run/step/audit payload storage | ❌ NO - not documented as built-in | ❌ NO - app-defined storage concern | ⚠️ PARTIAL - custom payload codecs/converters, not Laravel key config | ⚠️ PARTIAL - service-level data handling, not Laravel key config |
| Correlation and idempotency keys | ✅ YES - first-class `FlowExecutionOptions` with length validation and persisted reuse | ❌ NO - not documented as first-class execution metadata | ❌ NO - app-defined | ⚠️ PARTIAL - workflow/activity IDs and idempotency patterns | ⚠️ PARTIAL - execution names/tokens, service-specific semantics |
| Successful-step output aggregation | ✅ YES - persisted successful outputs rehydrate idempotent run reuse | ⚠️ PARTIAL - workflow/activity outputs exist, but this package contract is not documented | ❌ NO - app-defined | ✅ YES - workflow history/result model | ⚠️ PARTIAL - state input/output paths, not Laravel step result objects |
| Content-hash node result caching | ✅ YES - opt-in `#[Cacheable]` graph nodes serve outputs from `flow_node_cache` on a content-hash hit of (node type, resolved inputs, node config), with per-node TTL and redaction-gated writes that are skipped whenever redaction would alter the value | ⚠️ PARTIAL - durable engines memoize activity results in event history for deterministic REPLAY within an execution, not a cross-execution content-addressed result cache | ❌ NO - the state-machine component has no result-cache concept | ⚠️ PARTIAL - activity results are recorded in history for replay determinism; cross-execution result caching keyed by input is app-implemented | ❌ NO - no native input-keyed result cache; implement via a Lambda + external store (e.g. DynamoDB/S3) |
| Graph-level saga compensation (DAG) | ✅ YES - on graph failure only completed nodes roll back, in reverse-topological order by default (the opt-in `parallel` batching trades ordering for concurrency), via a `CompensatableNode` handler capability, per-node v1 compensators on compiled steps, and an always-last graph-level aggregate compensator; the run is marked `compensated` only on a full rollback | ⚠️ PARTIAL - saga/compensation is written imperatively inside workflow code; no declarative per-node compensation over a DAG | ❌ NO - the state-machine component has no compensation concept | ⚠️ PARTIAL - the saga pattern is a documented idiom (compensation stack in workflow code, e.g. the Saga class in the Java SDK), not a declarative per-node DAG capability | ⚠️ PARTIAL - rollback is modeled manually with `Catch` + cleanup states; no automatic reverse-topological compensation of completed states |
| Pre-execution plan + cost estimate (dry-run) | ✅ YES - `DryRunPlanner::plan()` statically returns the wave-by-wave execution plan plus a cost estimate summed from per-node `#[Cost]` hints, executing nothing and writing zero rows | ❌ NO - no documented static plan/cost preview of a workflow before execution | ❌ NO - the state-machine component has no plan/cost concept | ❌ NO - no native pre-execution plan or cost estimate for a workflow (history/replay is post-hoc) | ⚠️ PARTIAL - state machines can be validated/rendered (e.g. Workflow Studio), but there is no native per-state cost-estimate aggregation |
| Data-provenance / taint analysis over the graph | ✅ YES - a port declares `PortProvenance::Untrusted` / `Derived` / `Trusted` and an input can declare `requiresTrusted`; `GraphValidator` refuses to publish a graph where any path carries untrusted data into such a port, naming the full route from the source. Because wiring is stored data that nothing rewires at run time, the analysis is complete for the property rather than best-effort | ❌ NO - no data-provenance or taint concept in the execution model | ❌ NO - the state-machine component models transitions, not data, so it has nowhere to carry provenance | ❌ NO - no data-provenance or taint concept; payloads are opaque to the service (data converters transform them, they do not classify them) | ❌ NO - no data-provenance or taint concept; `Parameters`/`ResultPath` move data without classifying its origin |
| Self-contained, content-addressed run evidence | ✅ YES - `flow:forensics` exports one run as a digest-addressed JSON document carrying the run, the graph version it actually executed, and every node in order, verifiable offline by someone with no access to the database; the routing check re-runs the pure router over recorded outputs to prove the recorded inputs follow, and reports `unverifiable` as a distinct state rather than a pass | ❌ NO - not documented as built-in | ❌ NO - the component keeps no execution record of its own | ⚠️ PARTIAL - complete event history is durable and exportable via the Web UI/CLI, but it is a service record you trust the service for, not a self-contained artifact a third party can verify offline | ⚠️ PARTIAL - execution history is retained and readable via the console/API, but it is a managed service record rather than a portable, content-addressed, independently verifiable bundle |
| Approval gate as a declarative DAG node | ✅ YES - the built-in `flow.approval` graph node pauses a run with the same hashed one-time token and `Flow::resume()`/`Flow::reject()` API as the v1 step gate; approval re-advances the queued coordinator (further gates/fan-out behave as in a normal run), reject auto-triggers `GraphSaga` compensation of completed upstream nodes | ⚠️ PARTIAL - model manually as a long-running workflow/activity awaiting a signal; no declarative per-node pause primitive over a DAG | ❌ NO - the state-machine component has no DAG execution model or pause-for-approval primitive | ⚠️ PARTIAL - signals/`await_condition` are the idiom for human-in-the-loop, not a declarative per-node pause state | ✅ YES - a `Task` state's `.waitForTaskToken` callback pattern is precisely a per-node (per-state) pause primitive in their state-machine DAG |
| Explicit per-port branching (skip the branch not taken) | ✅ YES - `NodeResult::branch()` activates only the listed output ports; nodes reachable only through dead wires are skipped (never run, recorded `skipped`), the run still finishes `succeeded`, and a join with any live wire still runs; strictly opt-in, so existing graphs are unchanged | ⚠️ PARTIAL - no declarative branching construct: a workflow is a PHP class, and the documented examples branch with ordinary PHP code rather than a wired DAG | ⚠️ PARTIAL - transitions blocked by guards; a guard blocks a transition rather than routing to another path, and the caller applies the transition it wants | ⚠️ PARTIAL - a workflow is code in a general-purpose language, so ordinary control flow applies; there is no declarative branch on a wired graph | ✅ YES - the `Choice` state evaluates its rules in order, takes the first match's `Next`, otherwise `Default` |
| Engine-resumed timed pause (delay/timer) | ✅ YES - `NodeResult::pausedUntil()`: a queued node is persisted `paused` with `resume_at` and a delayed job resumes it without a worker sleeping, `flow:resume-due-timers` is the idempotent safety net, and a synchronous run sleeps inline only up to a configurable cap | ✅ YES - durable timers via `timer($duration)` inside workflow code, which survive restarts | ❌ NO - the Workflow component documents no timers, delays or scheduled transitions; transitions happen only when the application applies them | ✅ YES - durable Timers (`sleep`) are persisted by the Temporal Service and do not tie up a Worker | ✅ YES - the `Wait` state pauses for `Seconds` or until a `Timestamp` (up to one year on Standard workflows) |
| Opt-in live broadcasting of run/node progress | ✅ YES - `laravel-flow.broadcasting.enabled` streams node transitions + an aggregate progress snapshot on a private per-run channel over whatever driver (Reverb/Pusher/etc.) the host app already configures; package only emits, zero dispatches when disabled | ❌ NO - not documented as a built-in capability; a Laravel Echo integration would be app-assembled on top of the package's own events | ⚠️ PARTIAL - the component dispatches Symfony EventDispatcher transition events (guard/enter/completed); wiring those to a browser (e.g. via Mercure) is entirely app-implemented, not part of the component | ❌ NO - no native WebSocket/browser broadcast; the Web UI polls workflow history over gRPC/HTTP, and pushing live updates to a browser is an app-assembled pattern | ❌ NO - no native WebSocket broadcast; EventBridge can react to execution state-change events, but wiring that to a browser (e.g. via AppSync) is an assembled solution, not a native feature |
| Declarative trigger sources (schedule / event / webhook) | ✅ YES - the companion `padosoft/laravel-flow-connect` package ships three trigger types: `ScheduleTrigger` (a cron entry registered with Laravel's own Scheduler; malformed entries are skipped and logged, never fatal); `EventTrigger` (a host Laravel event maps to a run; a mapping failure never propagates into the host's own event-dispatch call stack); and an inbound signed `WebhookTrigger` (HMAC-SHA256 + timestamp-window replay protection, mirroring the package's own outbound webhook delivery scheme). All three implement one shared, `@api` `FlowTrigger` contract | ⚠️ PARTIAL - the sample app demonstrates a built-in webhook command that starts a workflow; schedule support exists at the durable-workflow server level, not confirmed as a declarative per-workflow package primitive; no documented host-Laravel-event trigger | ❌ NO - the Workflow component itself has no built-in trigger support; Symfony's separate Scheduler and Webhook components exist but require manually wiring an event subscriber to drive a transition | ⚠️ PARTIAL - first-class Schedules natively start a Workflow Execution on a cron/interval; no built-in signed inbound webhook - an app must implement its own HTTP endpoint calling the Temporal client to start or signal a workflow | ⚠️ PARTIAL - EventBridge Scheduler/Rules can start a state machine execution on a schedule or in response to an AWS event, but this is an external AWS service integration, not a package-native trigger; no built-in signed inbound webhook (requires an assembled API Gateway + Lambda solution) |
| Host-supplied read scoping of the dashboard | ✅ YES - `Contracts\DashboardReadScope` lets the host inject its own row predicate, which `FlowDashboardReadModel` applies to all five base queries (runs, nodes, audit, approvals, outbox) rather than only the run list, so a run the list hides cannot be read by id either; the package ships no implementation and stays free of any tenancy model of its own | ❌ NO - no read-model contract exists, so there is nothing to scope; consumers query Eloquent records directly and own the boundary entirely | ❌ NO - the component has no read model or execution store to restrict | ⚠️ PARTIAL - Namespaces are the isolation boundary and a pluggable authorizer gates API calls, but the read surface is the service's own; there is no host-supplied row predicate applied inside a read path | ⚠️ PARTIAL - IAM policies scope which state machines and executions a principal may list or describe; the granularity is the AWS resource, not an application-defined row predicate |
| Transaction-scoped transition writes | ✅ YES - owned mode keeps 3.1 repository transactions; embedded mode joins the host transaction and commits a local node handler with the node row, while external-effect nodes run outside that transaction | ⚠️ PARTIAL - package/app persistence model | ⚠️ PARTIAL - marking store/app transaction concern | ✅ YES - managed event-history durability | ✅ YES - managed execution-history durability |
| Runtime-abort recovery before surfacing infrastructure failures | ✅ YES - best-effort failure state plus compensation before rethrow | ⚠️ PARTIAL - retries/error handling, recovery policy is workflow-defined | ⚠️ PARTIAL - app-defined | ✅ YES - durable execution/retry recovery | ⚠️ PARTIAL - `Retry`, `Catch`, and redrive behavior |
| Per-node retry / backoff / dead-letter | ✅ YES - `#[Retry(tries, backoff, timeout)]` per graph node (attribute or per-placement `config['retry']` override); an exhausted real retry budget (`tries > 1`) drives the node to a `dead_letter` state while a single failed attempt stays `failed` | ✅ YES - Temporal-style activity retry policies (max attempts, backoff) | ❌ NO - the state-machine component has no retry/backoff model (retry is app/Messenger-level) | ✅ YES - first-class activity `RetryPolicy` (initial interval, backoff coefficient, max attempts, non-retryable errors) | ✅ YES - per-state `Retry`/`Catch` with interval, backoff rate, and max attempts |
| Retention pruning for persisted telemetry | ✅ YES - `flow:prune` keeps pending/running rows intact | ❌ NO - not documented as built-in | ❌ NO - app-defined | ⚠️ PARTIAL - service retention configuration, not package command | ⚠️ PARTIAL - managed history/log retention, not app command |
| Business-impact projection on every result | ✅ YES - `businessImpact` is part of every `FlowStepResult` | ❌ NO - not documented | ❌ NO - not a workflow component concern | ❌ NO - app-defined | ❌ NO - app-defined |
| Queue-backed workers today | ⚠️ PARTIAL - `Flow::dispatch()` queues an after-commit `RunFlowJob` with per-dispatch locking, configurable lock-held release delay, completed-duplicate no-op handling, guarded Laravel-native tries/backoff metadata, and sync/database queue coverage | ✅ YES - Laravel queue/worker support | ❌ NO - not native | ✅ YES - worker-based execution | ✅ YES - managed orchestration |
| Parallel DAG (graph) execution on the queue | ✅ YES - `Flow::dispatchGraph()` runs a node graph on the Laravel queue; a coordinator claims ready nodes under a per-run row lock and fans independent nodes out to per-node jobs, with lock-TTL + queue-retry recovery and no external service | ✅ YES - durable workflows execute activities on queue workers, including parallel activities | ❌ NO - synchronous state machine; async is app/Messenger-level, not a DAG executor | ✅ YES - worker-based durable execution with parallel activities / child workflows | ✅ YES - managed orchestration with a `Parallel` state |
| Declarative fan-out / map / sub-flows | ✅ YES - built-in `flow.subflow` / `flow.foreach` / `flow.map` nodes fan out over items with `maxConcurrency` and an ordered, exactly-once join (sequential batches on the sync runner, real capped concurrency on the queued runner) | ⚠️ PARTIAL - parallel activities and child workflows are expressible in workflow code, not as declarative fan-out nodes | ❌ NO - no fan-out or sub-workflow concept | ⚠️ PARTIAL - child workflows and parallel activities are first-class primitives but still code-driven, not declarative fan-out nodes | ✅ YES - first-class `Map` (incl. distributed) and `Parallel` states with concurrency control |
| Declarative repeat-until / bounded poll | ✅ YES - built-in `flow.repeat` runs a published child flow sequentially until a `ConditionEvaluator` group matches, with required `maxIterations`, durable delay/backoff, and one ledger row per iteration | ⚠️ PARTIAL - workflow code can loop and `continueAsNew()`; there is no declarative until-node | ⚠️ PARTIAL - a transition can return to an earlier place; the application still decides when to apply it | ⚠️ PARTIAL - polling is a documented code pattern (activity retry or child workflow + Continue-As-New), not a declarative graph node | ⚠️ PARTIAL - a `Choice` state can loop back, usually with `Wait`; there is no first-class until-node with a child-run ledger |
| Replay/redrive of failed executions today | ⚠️ PARTIAL - `flow:replay {runId}` creates a new linked run from persisted terminal input and warns on definition drift; deterministic event-history replay is not shipped | ⚠️ PARTIAL - durable long-running workflow model; exact replay semantics differ | ❌ NO - not native | ✅ YES - deterministic replay/event history | ✅ YES - Standard Workflow redrive |
| Low setup friction | ✅ YES - `composer require` plus optional config/migration publish | ⚠️ PARTIAL - Laravel queues/workers and optional Waterline UI | ✅ YES - Composer package and framework config | ❌ NO - service/cluster plus workers | ❌ NO - AWS account, IAM, state-machine definitions |
| Self-hosted with no external workflow service | ✅ YES - runs inside the Laravel app; DB optional | ✅ YES - Laravel app/queue infrastructure | ✅ YES - application component | ❌ NO - requires Temporal service/cluster | ❌ NO - AWS-managed service |
| Open-source package/license | ✅ YES - Apache-2.0 | ✅ YES - MIT | ✅ YES - MIT | ✅ YES - MIT core/server and SDKs | ❌ NO - proprietary managed service |

Competitor snapshot checked against Durable Workflow, Symfony Workflow, Temporal, and AWS Step Functions documentation on 2026-05-05; the content-hash node-cache row was added 2026-07-10, the graph-level saga, pre-execution plan/cost, and approval-gate-as-a-DAG-node rows on 2026-07-12, the opt-in live broadcasting and declarative-trigger-sources rows on 2026-07-13, the run-evidence and taint-analysis rows on 2026-08-26, and the repeat-until row on 2026-12-31, all against the same systems' documented execution/replay, saga-pattern, tooling, human-in-the-loop/callback, real-time-notification, scheduling/eventing, and looping/polling models. `laravel-flow` is **deliberately positioned** as the lightest Laravel-native dependency in the table. If you already run Temporal or AWS Step Functions and need their queue/replay/redrive guarantees today, use them. If you want saga semantics, dry-run, business-impact projection, opt-in persistence, signed webhook delivery, headless dashboard contracts, and a companion web admin UI inside an existing Laravel app, this is the package.

---

## Installation

```bash
composer require padosoft/laravel-flow
```

Publish the config (optional — the engine works with defaults):

```bash
php artisan vendor:publish --tag=laravel-flow-config
```

Publish the v0.2 persistence migrations only when you are opting into DB-backed storage:

```bash
php artisan vendor:publish --tag=laravel-flow-migrations
php artisan migrate
```

The in-memory engine path still works without migrations. To persist runtime runs, enable `LARAVEL_FLOW_PERSISTENCE_ENABLED=true`; dry-runs remain simulation-only and do not write to the database.

Prune old terminal persistence records with the built-in retention command:

```bash
php artisan flow:prune --days=90 --dry-run
php artisan flow:prune --days=90
```

`flow:prune` deletes only terminal runs (`succeeded`, `failed`, `compensated`, `aborted`) with `finished_at` older than the cutoff. Matching `flow_run_nodes` and `flow_audit` rows are deleted in the same batch transaction; running and pending rows are left untouched. Use `LARAVEL_FLOW_RETENTION_DAYS=90` to make `--days` optional, and `--force` for non-interactive production runs.

Replay a terminal persisted run as a new linked run:

```bash
php artisan flow:replay 00000000-0000-4000-8000-000000000001
```

`flow:replay` reads the original persisted input and current registered definition, then creates a fresh persisted run with `replayed_from_run_id` pointing at the original. It does not mutate the original run and refuses to replay pending/running rows. If the stored step names/handlers differ from the current definition, the command warns and still uses the current definition. Redacted persisted input stays redacted during replay.

> **Requirements**
> - PHP 8.5+ (3.0; 2.x supports PHP 8.3+)
> - Laravel 13.x

---

## Quick start

```php
use Padosoft\LaravelFlow\Facades\Flow;
use Padosoft\LaravelFlow\FlowContext;
use Padosoft\LaravelFlow\FlowStepHandler;
use Padosoft\LaravelFlow\FlowStepResult;

// 1. Define a handler.
class ValidatePromotionInput implements FlowStepHandler
{
    public function execute(FlowContext $context): FlowStepResult
    {
        if ($context->input['discount_pct'] > 90) {
            return FlowStepResult::failed(new \DomainException('Discount > 90%'));
        }

        return FlowStepResult::success(['validated_at' => now()->toIso8601String()]);
    }
}

// 2. Register a flow.
Flow::define('promotion.create')
    ->withInput(['brand', 'discount_pct'])
    ->step('validate', ValidatePromotionInput::class)
    ->register();

// 3. Execute.
$run = Flow::execute('promotion.create', ['brand' => 'acme', 'discount_pct' => 25]);

if ($run->status === \Padosoft\LaravelFlow\FlowRun::STATUS_SUCCEEDED) {
    // Done.
} else {
    // $run->failedStep tells you which step blew up.
    // $run->compensated tells you whether rollback ran.
}
```

---

## Usage examples

### Correlation, idempotency, and the subject a run acts for

```php
use Padosoft\LaravelFlow\FlowExecutionOptions;

$run = Flow::execute(
    'promotion.create',
    $input,
    FlowExecutionOptions::make(
        correlationId: 'checkout-2026-0001',
        idempotencyKey: 'tenant-42:promotion-abc',
        subject: 'user:42', // who the run acts FOR (optional)
    ),
);
```

When persistence is enabled, `correlationId`, `idempotencyKey`, and `subject` are stored on `flow_runs`. All values are trimmed, empty strings become `null`, and non-empty values are limited to 255 characters to match the published migrations. A later persisted execution with the same idempotency key returns the existing run state without executing handlers again. Dry-runs still avoid persistence writes.

`subject` records **who the run acts for** (e.g. an IAM subject reference like `user:42`) when a run is started on behalf of someone — an agent-initiated run, a delegated tool call. It is the sanctioned place for that identity: `flow_runs.input` is persisted unredacted, so never smuggle identity (or tokens) through the run input. Replays inherit the source run's subject unless the caller explicitly re-states it, and — like the other identity fields — the stored value is immutable once the run row exists.

### Queue dispatch foundation

```php
use Padosoft\LaravelFlow\FlowExecutionOptions;

Flow::dispatch(
    'promotion.create',
    $input,
    FlowExecutionOptions::make(
        correlationId: 'checkout-2026-0001',
        idempotencyKey: 'tenant-42:promotion-abc',
    ),
);
```

`Flow::dispatch()` validates the registered definition and required input before queuing `RunFlowJob`. The job dispatches after the current database transaction commits and takes a per-dispatch cache lock before execution; duplicate deliveries that find the lock held are released after the smaller of `queue.lock_retry_seconds` and `queue.lock_seconds`, while duplicates that arrive after the dispatch completed are acknowledged as no-ops. Configure `queue.tries` and `queue.backoff_seconds` to stamp Laravel-native retry metadata into the queued job payload for workers and Horizon. Because async Laravel workers retry the whole `RunFlowJob` from the beginning, policies that can re-run a flow are rejected until step-level retry semantics are available. The `sync` queue driver ignores worker retry metadata and remains allowed for local/test dispatches. The worker resolves the current `FlowEngine` and executes the same definition with the serialized input and execution options. Compensation still defaults to reverse-order rollback; set `compensation_strategy=parallel` only for flows whose compensators are independent and idempotent.

### Approval gates

```php
Flow::define('promotion.publish')
    ->step('prepare', PreparePromotion::class)
        ->compensateWith(UndoPreparedPromotion::class)
    ->approvalGate('manager')
    ->step('publish', PublishPromotion::class)
    ->register();

// Enable laravel-flow.persistence.enabled before executing so a persisted approval token is issued.
$pausedRun = Flow::execute('promotion.publish', $input);
$token = $pausedRun->approvalTokens['manager']->plainTextToken;

$resumedRun = Flow::resume($token, ['decision' => 'approved'], ['user_id' => 123]);
// To reject instead of approving that pending token:
// $rejectedRun = Flow::reject($token, ['reason' => 'duplicate'], ['user_id' => 123]);
```

Approval resume/reject requires persistence and a shared cache store that supports Laravel atomic locks. Custom persistence backends must bind their approval backend to `ApprovalRepository`, implement `ApprovalDecisionRepository` on that approval backend for decided-token lookup, run-status-conditional consumes, and one-time pending-token reissue for downstream approval gates, return a `ConditionalRunRepository` from `FlowStore::runs()` for paused-run claims, keep the approval backend and `FlowStore::runs()` on the same durable storage boundary so conditional consumes and paused-run claims observe the same run state, and apply the package payload redactor consistently to approval decision JSON. Backends that delegate approval JSON redaction to laravel-flow can implement `RedactorAwareApprovalRepository` so `Flow::resume()` / `Flow::reject()` inject the same execution-frozen redactor used for step/run writes. The process-local `array` cache store is rejected for approval decisions because concurrent HTTP/API requests would not share the lock. The decision lock is keyed by run, so retries of older gate tokens serialize with a later gate resume on the same run. The plain token is returned only on the immediate paused run, while `flow_approvals` stores the current token hash, at most one previous hash for a reissued downstream-gate token, expiry, redacted decision payload, and redacted actor metadata. Custom approval repositories that support downstream token reissue must resolve both current and previous hashes in lookup, consume, and expiry paths so both handed-out tokens remain valid until expiry or decision. If a retry of an older approved token finds the run paused at a later approval gate, Laravel Flow can rotate that later gate's pending token hash once while it is still unexpired, keep the previous hash valid, refresh the paused-step expiry metadata, and return a fresh plain token on the current run. If the per-run lock is already held, old-token retries ask the caller to retry instead of returning a tokenless paused run or reissuing without owning the lock. `Flow::resume()` marks the approval gate succeeded and continues from the next unfinished step without rerunning prior or already-persisted downstream successes. If a duplicate resume sees that the run is already `running`, it returns the current persisted state instead of re-entering downstream handlers while another process may still own the side effect. Later steps receive the stored approval payload and stored approval actor metadata, so configured secret keys are redacted before handler context is reconstructed. `Flow::reject()` records the gate as failed and runs compensators for prior completed steps. Resume reconstructs context from persisted input and step outputs, so values redacted before storage remain redacted after resume.

### Signed webhook outbox delivery

```php
php artisan flow:deliver-webhooks

// Tune throughput and pacing for transient errors.
php artisan flow:deliver-webhooks --batch=10 --sleep-ms=250
```

`flow:deliver-webhooks` processes pending rows from `flow_webhook_outbox` and sends signed HTTP POST payloads to `laravel-flow.webhook.url`. Each call can be retried with exponential backoff and a configurable attempt cap. Rows are marked `delivered`, `pending` (with a future `available_at`), or `failed`.

The command requires `laravel-flow.webhook.enabled=true` and a non-empty valid `laravel-flow.webhook.url`.

### Compensation chain (saga rollback)

```php
class PersistPromotion implements FlowStepHandler { /* writes a DB row */ }
class ReversePromotion implements FlowCompensator  { /* deletes the row */ }

Flow::define('promotion.create')
    ->withInput(['brand', 'discount_pct'])
    ->step('validate', ValidatePromotionInput::class)
    ->step('persist', PersistPromotion::class)
        ->compensateWith(ReversePromotion::class)
    ->step('publish', PublishPromotionToCDN::class)  // imagine this fails
    ->register();

$run = Flow::execute('promotion.create', $input);

// If 'publish' fails:
//   $run->status      === FlowRun::STATUS_FAILED
//   $run->failedStep  === 'publish'
//   $run->compensated === true   // ReversePromotion ran
```

### Dry-run / impact projection

```php
class SimulatePromotionImpact implements FlowStepHandler
{
    public function execute(FlowContext $context): FlowStepResult
    {
        $impact = [
            'expected_users_reached' => 12_400,
            'projected_revenue_eur'  => 18_900.00,
        ];

        return FlowStepResult::success(output: [], businessImpact: $impact);
    }
}

Flow::define('promotion.create')
    ->step('simulate', SimulatePromotionImpact::class)
        ->withDryRun(true)
    ->step('persist', PersistPromotion::class)        // skipped in dry mode
    ->register();

$dryRun = Flow::dryRun('promotion.create', $input);

$businessImpact = $dryRun->stepResults['simulate']->businessImpact;
// ['expected_users_reached' => 12400, 'projected_revenue_eur' => 18900.00]
```

### Subscribing to the audit trail

```php
use Illuminate\Support\Facades\Event;
use Padosoft\LaravelFlow\Events\FlowStepStarted;
use Padosoft\LaravelFlow\Events\FlowStepCompleted;
use Padosoft\LaravelFlow\Events\FlowStepFailed;
use Padosoft\LaravelFlow\Events\FlowCompensated;

Event::listen(function (FlowStepStarted $e) {
    logger()->info('flow.step.started', [
        'flow_run_id'     => $e->flowRunId,
        'definition_name' => $e->definitionName,
        'step_name'       => $e->stepName,
        'dry_run'         => $e->dryRun,
    ]);
});

Event::listen(function (FlowStepFailed $e) {
    // Wire to Sentry / Datadog / your audit table.
});
```

### Import / export flow definitions (v2 preview)

The Flow 2.0 graph-definition store ships with two Artisan commands:

```bash
# Export the latest PUBLISHED version (or an explicit one) as canonical JSON
php artisan flow:export order-refund --file=order-refund.json
php artisan flow:export order-refund --definition-version=3   # --version is reserved by Symfony

# Import a canonical JSON file as a NEW draft version (optionally publish it)
php artisan flow:import order-refund.json --name=order-refund-copy --publish

# Import a ModelsGenerator "Flow v2" export (structural mapping only:
# semantic validation against your node catalog runs at publish time)
php artisan flow:import descrivi-immagine.json --format=flow2 --name=describe-image
```

Errors (missing file, invalid JSON, graph violations, signature mismatches) are reported as aggregated human-readable messages with a non-zero exit code. Full authoring documentation for the v2 graph surface lands with the Flow Studio release.

### Running user-built automations (3.0)

A host application that lets its users build automations stores each one as a versioned graph definition and runs it by id:

```php
use Padosoft\LaravelFlow\Facades\Flow;
use Padosoft\LaravelFlow\FlowExecutionOptions;

// Name or row id; version null = latest published. The run is pinned to that version.
$runId = Flow::dispatchDefinition('remind-missing-clock-out', null, ['person_id' => 42], FlowExecutionOptions::make(
    metadata: ['automation_id' => 7],   // stored on the run, carried by every event
    maxSteps: 200,                        // per-run budget (config limits.* for defaults)
    maxFanOut: 500,
    queue: 'automations',
));

$result = Flow::runDefinition('remind-missing-clock-out', 3, $input);   // synchronous
$preview = Flow::dryRunDefinition('remind-missing-clock-out', null, $input);

// A finished run can be retried: succeeded nodes are copied, never executed again.
$retryId = Flow::retryRun($runId);                        // everything that did not succeed
$retryId = Flow::retryRun($runId, 'send-mail', $actor);   // from a node, with its descendants
$retryId = Flow::rerunNode($runId, 'send-mail', $actor);  // that node only
```

Every node receives `NodeContext::$idempotencyKey` = sha256(root run id | node id), the same in the original run and in every retry: use it as the idempotency key of an external call so a retry never repeats an action that already happened.

**Tenant / host context.** Bind a resolver that captures the context at dispatch and restores it in every job before any query:

```php
use Closure;
use Padosoft\LaravelFlow\Contracts\ExecutionContextResolver;

final class TenantContextResolver implements ExecutionContextResolver
{
    public function capture(): array
    {
        return ['tenant' => app(CurrentTenant::class)->id()];   // your app's own tenant lookup
    }

    public function restore(array $context, Closure $callback): mixed
    {
        // switch to the tenant (connection, cache prefix...), run, switch back
        return app(CurrentTenant::class)->runAs($context['tenant'] ?? null, $callback);
    }
}
// config/laravel-flow.php: 'context_resolver' => TenantContextResolver::class,
```

**Nodes** can implement `Node\DeclaresQueue::queue(): ?string` (e.g. AI nodes on their own queue) and `Node\DeclaresTimeout::timeoutSeconds(): int` (a queued attempt is interrupted with `SIGALRM` and ends `timed_out`).

**Conditions.** The built-in `flow.conditions` node routes its data to `true` or `false` from a nested AND/OR group (depth 3):

```json
{"group": {"op": "and", "items": [
  {"field": "hours", "operator": "gt", "value": 8},
  {"op": "or", "items": [
    {"field": "person.department", "operator": "in", "value": ["warehouse", "shop"]},
    {"field": "contract.ends_at", "operator": "within_days", "value": 30}
  ]}
]}}
```

Fields are dotted paths into the data by default; bind `Contracts\ConditionFieldResolver` (`conditions.field_resolver`) to read them from elsewhere. `Conditions\ConditionEvaluator::evaluate($group, $valueOf)` is the same evaluator as a pure static class.

**Approvers.** Bind `Contracts\ApproverResolver` (`approval.approver_resolver`): `approversFor()` is stored on the approval and announced by `Events\ApprovalRequested`; `canApprove($actor, ...)` is checked by `resume`/`reject` before the token is consumed (`ApproverNotAllowedException` otherwise).

**Events** for the host: `RunStarted`, `RunSucceeded`, `RunFailed`, `NodeSucceeded`, `NodeFailed`, `NodeTimedOut`, `ApprovalRequested`, `ApprovalExpired` — with the run metadata, once per transition, also on the queued executor.

**Statistics.** `flow:prune` keeps daily counts per definition in `flow_run_daily_stats` before deleting old runs.

### Launching procedures on request (3.1)

3.1 adds what a host needs to let people (or a chat, or a scheduler) launch a published definition with parameters and get an answer back. Everything is additive: no signature changed and the checksum of existing definitions is the same.

#### Input schema

A definition declares its parameters in its graph metadata, `metadata['input_schema']` (no new envelope field, so existing checksums do not move). `dispatchDefinition()`, `runDefinition()` and `dryRunDefinition()` validate and normalize the input **before anything is written**: an invalid launch throws `Exceptions\InputSchemaViolationException` and leaves no run, and the run only ever sees the normalized values (undeclared keys are dropped).

```php
use Padosoft\LaravelFlow\Exceptions\InputSchemaViolationException;
use Padosoft\LaravelFlow\Graph\GraphDefinition;
use Padosoft\LaravelFlow\Input\InputSchema;

$graph = new GraphDefinition($nodes, $connections, ['input_schema' => [
    'path' => '',                       // '' = the whole input; or a dotted path such as 'data.params'
    'fields' => [
        ['key' => 'period', 'type' => 'date_range', 'required' => true, 'default' => 'previous_month'],
        ['key' => 'format', 'type' => 'enum', 'options' => ['pdf', 'xlsx'], 'default' => 'pdf'],
        ['key' => 'people', 'type' => 'ref', 'ref_type' => 'person', 'multiple' => true, 'max' => 50],
        ['key' => 'notify', 'type' => 'boolean', 'default' => false],
    ],
]]);

try {
    $runId = Flow::dispatchDefinition('monthly-report', null, $request->all(), FlowExecutionOptions::make(timezone: 'Europe/Rome'));
} catch (InputSchemaViolationException $e) {
    $e->errors();   // ['people' => 'max'] — field key => code, never the values
}

$form = Flow::inputSchema('monthly-report')->fields();    // render the launch form
InputSchema::errorsFor($schemaFromAForm);                 // list<string>, validate before saving
```

Types: `string` (trimmed, `max_length` default 200, at most 2000), `integer`, `number`, `boolean` (true/false, 1/0, "1"/"0", "true"/"false", "si"/"no"), `date` (`Y-m-d`), `date_range` (`{from, to}`), `month` (`Y-m`), `enum` (`options`), `ref` (an id of a host object: positive int or string up to 64 characters; `multiple` = a list of unique ids, at most `max`, default 200). `min` / `max` bound numbers, string lengths and the size of a multiple ref. At most 30 fields with keys matching `^[a-z][a-z0-9_]{0,39}$`. Defaults of `date`, `month` and `date_range` may be a relative token — `today`, `yesterday`, `tomorrow`, `current_month`, `previous_month`, `next_month`, `current_week` (Monday–Sunday), `previous_week`, `last_7_days`, `last_30_days` — resolved against now in `FlowExecutionOptions::$timezone` (default UTC). A missing, null or empty value takes the default, else fails with `required` when the field is required, else is null. Error codes: `required`, `type`, `format`, `enum`, `min`, `max`, `max_length`, `range`. `GraphValidator` refuses to publish a definition whose `input_schema` is not valid.

#### Idempotent dispatch

`dispatchDefinition()` and `dispatchGraph()` honour `FlowExecutionOptions::$idempotencyKey`: when a run of the **same definition** already used the key, its id is returned and nothing is created or queued — also when two launches race on the unique index (the loser reads the winner back). A key already used by another definition throws `FlowExecutionException`. `Flow::findRunIdByIdempotencyKey($key)` returns the run id or null.

```php
$runId = Flow::dispatchDefinition('monthly-report', null, $input, FlowExecutionOptions::make(idempotencyKey: "launch:{$requestId}"));
```

#### Dry-run effects

`GraphRunResult` now carries `$nodeTypes` (node id => type, topological order) and `effects()`: one entry per node that reached a state — skipped and blocked nodes included — with `node_id`, `type`, `state`, `outputs` and `error`, in topological order. In a dry run every handler receives `NodeContext::$dryRun = true` (nodes with side effects return `NodeResult::dryRunSkipped()`), the outputs of the nodes that ran are in `nodeOutputs`, and nothing is written.

```php
foreach (Flow::dryRunDefinition('monthly-report', null, $input)->effects() as $effect) {
    // ['node_id' => 'send', 'type' => 'mail.send', 'state' => 'skipped', 'outputs' => [], 'error' => null]
}
```

#### Run response

The built-in `flow.respond` node (category `flow`, name «Respond») is the run's answer to whoever launched it. Optional inputs: `in` (any, only to order it after its upstream), `text` (a string, or an array with a `testo` / `text` key — wire a text-writing node's output straight in), `columns` (`list<{key, label}>`, max 8), `rows` (`list<array<string, scalar|null>>`, max 50, only the column keys are kept, strings cut at 200 characters; with no columns they come from the first row), `attachments` (`list<{name, url?, ref?, mime?, size?, expires_at?}>`, max 10; a url must be http(s) or a site-relative path). Output `response` = `{text (max 4000 characters), columns, rows, attachments}`. It has no side effect, so it runs in dry runs too.

```php
$result = Flow::runDefinition('monthly-report', null, $input);
$result->response;                    // the response of the last succeeded flow.respond node, or null

$runId = Flow::dispatchDefinition('monthly-report', null, $input);
if (Flow::waitForRun($runId, timeoutMs: 8000) !== null) {   // terminal state, or null when still running
    $answer = Flow::runResponse($runId);                    // read back from the persisted node rows
}
```

Any handler can provide the response by implementing the marker interface `Node\ProducesRunResponse` (its `response` output is used). `waitForRun()` polls through `Illuminate\Support\Sleep` (fake it in tests) and returns at once with the `sync` queue.

---

## Embedded mode

Use embedded mode when the host already owns process state, approvals, outbox, and tenant isolation. Flow still runs the graph, dry-run, saga order, control nodes, and AI nodes.

```php
'persistence' => [
    'enabled' => true,
    'mode' => env('LARAVEL_FLOW_PERSISTENCE_MODE', 'owned'), // owned|embedded
    'tenant_key' => env('LARAVEL_FLOW_TENANT_KEY', 'org_id'),
],
'embedded' => [
    'system_connection' => env('LARAVEL_FLOW_SYSTEM_CONNECTION', null),
],
```

Rules:

- `FlowStore::transaction()` joins an open transaction on the store connection and leaves the commit to the host.
- A local node handler and the node row share that commit. Retry backoff and inline timer sleep stay outside the node transaction. An open host transaction refuses a backoff greater than zero and an inline timer sleep.
- Node units use `ManagesNodeTransactions` when the store implements it. A store that implements only `FlowStore` falls back to `transaction()`.
- A node that calls the network or a model implements `Node\DeclaresExternalEffects`. Flow calls it with no open store transaction, then reopens and writes the node row. `Node\AppliesExternalResult::apply()` runs in that reopened transaction only after a successful external call. An open host transaction refuses the external call.
- `flow:resume-due-timers` uses `SystemRunLookup`. Under PostgreSQL row security, set `embedded.system_connection` to a connection whose role has `BYPASSRLS`.
- `flow.approval` calls the host gate chosen by `ApprovalGateResolver` (node config `approval_gate`, then node type). The host resumes with `Flow::resumeFromHostGate()` inside the decision transaction.
- Bind `OutboxRepository` to the host publisher. Lease fencing applies only in embedded mode. Owned mode keeps the 3.1 `attempts` compare.
- Jobs carry run id, domain id, and tenant. Re-running a job does not repeat a terminal node.
- Publish `laravel-flow-embedded-migrations` only for embedded mode on the Flow tables. The standard migrations tag keeps global idempotency uniqueness.

Hosts that stay on the owned store need no change. Full host checklist: [`docs/EMBEDDED_MODE.md`](docs/EMBEDDED_MODE.md).

## Configuration reference

```php
// config/laravel-flow.php
$queueLockSeconds = env('LARAVEL_FLOW_QUEUE_LOCK_SECONDS', 3600);
$queueLockRetrySeconds = env('LARAVEL_FLOW_QUEUE_LOCK_RETRY_SECONDS', 30);
$queueTries = env('LARAVEL_FLOW_QUEUE_TRIES', null);
$queueBackoffSeconds = env('LARAVEL_FLOW_QUEUE_BACKOFF_SECONDS', null);
$approvalTokenTtlMinutes = env('LARAVEL_FLOW_APPROVAL_TOKEN_TTL_MINUTES', 1440);
$webhookTimeoutSeconds = env('LARAVEL_FLOW_WEBHOOK_TIMEOUT_SECONDS', 5);
$webhookRetryBaseDelaySeconds = env('LARAVEL_FLOW_WEBHOOK_RETRY_BASE_DELAY_SECONDS', 30);
$webhookMaxAttempts = env('LARAVEL_FLOW_WEBHOOK_MAX_ATTEMPTS', 3);

return [
    'default_storage'        => env('LARAVEL_FLOW_STORAGE', null),
    'persistence'            => [
        'enabled'   => env('LARAVEL_FLOW_PERSISTENCE_ENABLED', false),
        'redaction' => [
            'enabled'     => env('LARAVEL_FLOW_REDACTION_ENABLED', true),
            'replacement' => env('LARAVEL_FLOW_REDACTION_REPLACEMENT', '[redacted]'),
            'keys'        => ['api_key', 'authorization', 'password', 'secret', 'token'],
        ],
        'retention' => [
            'days' => env('LARAVEL_FLOW_RETENTION_DAYS', null),
        ],
    ],
    'queue'                  => [
        'lock_store'   => env('LARAVEL_FLOW_QUEUE_LOCK_STORE', null),
        'lock_seconds' => is_numeric($queueLockSeconds) && (int) $queueLockSeconds >= 1
            ? (int) $queueLockSeconds
            : 3600,
        'lock_retry_seconds' => is_numeric($queueLockRetrySeconds) && (int) $queueLockRetrySeconds >= 1
            ? (int) $queueLockRetrySeconds
            : 30,
        'tries' => $queueTries,
        'backoff_seconds' => $queueBackoffSeconds, // set LARAVEL_FLOW_QUEUE_BACKOFF_SECONDS=5,30,120 for a retry schedule
    ],
    'approval'               => [
        'token_ttl_minutes' => is_numeric($approvalTokenTtlMinutes) && (int) $approvalTokenTtlMinutes >= 1
            ? (int) $approvalTokenTtlMinutes
            : 1440,
    ],
    'webhook'               => [
        'enabled' => env('LARAVEL_FLOW_WEBHOOK_ENABLED', false),
        'url' => env('LARAVEL_FLOW_WEBHOOK_URL', ''),
        'secret' => env('LARAVEL_FLOW_WEBHOOK_SECRET', null),
        'retry_base_delay_seconds' => is_numeric($webhookRetryBaseDelaySeconds) && (int) $webhookRetryBaseDelaySeconds > 0
            ? (int) $webhookRetryBaseDelaySeconds
            : 30,
        'max_attempts' => is_numeric($webhookMaxAttempts) && (int) $webhookMaxAttempts > 0
            ? (int) $webhookMaxAttempts
            : 3,
        'timeout_seconds' => is_numeric($webhookTimeoutSeconds) && (int) $webhookTimeoutSeconds >= 1
            ? (int) $webhookTimeoutSeconds
            : 5,
    ],
    'audit_trail_enabled'    => env('LARAVEL_FLOW_AUDIT_ENABLED', true), // events; DB audit rows require this=true, persistence.enabled=true, and a non-dry-run execution
    'dry_run_default'        => env('LARAVEL_FLOW_DRY_RUN_DEFAULT', false),
    'step_timeout_seconds'   => (int) env('LARAVEL_FLOW_STEP_TIMEOUT', 300), // v0.2
    'compensation_strategy'  => env('LARAVEL_FLOW_COMPENSATION', 'reverse-order'), // reverse-order|parallel
    'compensation_parallel_driver' => env('LARAVEL_FLOW_COMPENSATION_PARALLEL_DRIVER', 'process'),
];
```

| Key                       | Default          | Effect                                                                                            |
| ------------------------- | ---------------- | ------------------------------------------------------------------------------------------------- |
| `default_storage`         | `null`           | DB connection used by persistence repositories. Inherits app default when `null`.                 |
| `persistence.enabled`     | `false`          | Enables synchronous engine writes to `flow_runs` and `flow_run_nodes`; `flow_audit` writes also require `audit_trail_enabled=true` and a non-dry-run execution. Dry-runs do not write. |
| `persistence.mode`        | `owned`          | `owned` keeps the 3.1 Eloquent store. `embedded` joins the host transaction and uses host gates/outbox when those contracts are bound. |
| `persistence.tenant_key`  | `org_id`         | Column stamped on Flow rows in embedded mode when the host still uses those tables. |
| `embedded.system_connection` | `null`        | Laravel connection whose role has `BYPASSRLS`, used by the timer sweeper under PostgreSQL row security. |
| `persistence.redaction`   | common secrets   | Redacts configured JSON payload keys before run, step, and audit payloads are stored.             |
| `persistence.retention.days` | `null`         | Default retention window for `php artisan flow:prune`; pass `--days` to override per run.         |
| `queue.lock_store`        | `null`           | Cache store used for queued run locks and approval resume/reject locks. When `null`, `Flow::dispatch()` captures the current `cache.default` store into the job; queued workers require a shared atomic lock store, while process-local `array` is accepted only with the `sync` queue driver. Approval resume/reject always rejects `array`. |
| `queue.lock_seconds`      | `3600`           | TTL for the per-dispatch queue lock used by `RunFlowJob` and the per-run approval decision lock used by `Flow::resume()` / `Flow::reject()`; set it longer than the expected maximum queued run or approval resume/reject runtime because Laravel's portable lock contract cannot renew it. |
| `queue.lock_retry_seconds` | `30`            | Delay before a duplicate delivery retries when the per-dispatch lock is still held; the job caps it at `queue.lock_seconds`. |
| `queue.tries`             | `null`           | Optional Laravel job attempts value stamped onto `RunFlowJob`; `null` leaves the worker/connection default in control, while `0` preserves Laravel's unlimited-retry semantics. Async values that can retry the whole run are rejected until step-level retry or replay semantics are available. |
| `queue.backoff_seconds`   | `null`           | Optional Laravel job backoff value stamped onto `RunFlowJob`; use a single integer or comma-separated/list values such as `5,30,120`. Async backoff schedules that can retry the whole run are rejected until step-level retry or replay semantics are available. |
| `approval.token_ttl_minutes` | `1440`        | Expiry window for `ApprovalTokenManager` one-time tokens consumed by `Flow::resume()` / `Flow::reject()`. Only token hashes are stored in `flow_approvals`; the plain token is returned once from issuance. |
| `definitions.signing_secret` | `null`        | Optional HMAC-SHA256 secret (env `LARAVEL_FLOW_DEFINITIONS_SIGNING_SECRET`) for the v2 graph-definition store: definitions are signed on write and verified on every load (checksum recomputed from the stored graph); tampered rows throw `DefinitionSignatureException`. `null` disables signing. |
| `definitions.persist_registered` | `false` (env `LARAVEL_FLOW_DEFINITIONS_PERSIST_REGISTERED`) | When `true`, `Flow::registerDefinition()`/`define()->register()` additionally compiles the v1 definition to a graph and saves it as a deduped versioned draft in `flow_definitions`; the matched/produced version+checksum is then pinned onto `flow_runs.definition_version`/`definition_checksum` for that definition's next run, enabling `flow:replay`'s checksum-aware drift warning. `false` (default) keeps registration purely in-memory as in v1, with no database writes and unpinned runs. |
| `webhook.enabled`         | `false`          | Enables signed lifecycle delivery. Set `true` only when your app can reach the webhook URL from the command schedule or worker. |
| `webhook.url`             | `''`             | URL endpoint receiving lifecycle event JSON from `flow:deliver-webhooks`; the command rejects empty or syntactically invalid URL values (HTTPS strongly recommended for production). |
| `webhook.secret`          | `null`           | Shared HMAC secret for signing `X-Laravel-Flow-Signature: t=...,v1=...` headers. Leave empty to disable signing. |
| `webhook.retry_base_delay_seconds` | `30`    | Base delay (seconds) for exponential backoff between outbox retries. |
| `webhook.max_attempts`    | `3`              | Maximum delivery attempts before `flow_webhook_outbox.status` becomes `failed`. |
| `webhook.timeout_seconds` | `5`              | Per-request delivery timeout in seconds (must be >=1). |
| `audit_trail_enabled`     | `true`           | When `false`, suppresses every `FlowStep*` / `FlowCompensated` event and persisted audit row; persisted audit rows also require persistence and a non-dry-run execution. |
| `dry_run_default`         | `false`          | When `true`, `Flow::execute()` behaves like `dryRun()` — guard rail for staging environments.     |
| `step_timeout_seconds`    | `300`            | Reserved for follow-up queued step execution; the current `RunFlowJob` dispatch slice does not enforce per-step timeouts. |
| `compensation_strategy`   | `reverse-order`  | Supported values are `reverse-order` and `parallel`; use `parallel` only when completed compensators are independent, idempotent, and safe without reverse-order dependencies. |
| `compensation_parallel_driver` | `process`    | Laravel Concurrency driver used only for `compensation_strategy=parallel` and only when the engine uses the global Laravel container; set `sync` for deterministic local/tests or `process`/`fork` for actual parallelism when your app supports it. If the driver cannot be resolved or run, the engine falls back to injected-container in-process compensation. |

When persistence is enabled, synchronous `FlowStep*` listener or persistence failures are rethrown after the engine records best-effort recovery state and compensates completed steps. `FlowCompensated` listener failures are swallowed after the compensation audit row is durable so rollback is not interrupted. Wrap `Flow::execute()` in application-level exception handling anywhere infrastructure outages must be surfaced separately from business step failures.

Custom `FlowStore` implementations that need the same per-execution `PayloadRedactor` used by engine error-text sanitization should implement `Padosoft\LaravelFlow\Contracts\RedactorAwareFlowStore`. The engine calls `withPayloadRedactor()` once per persisted execution before writing run, step, and audit telemetry; implementations that keep transaction state on the store should return the same instance or a state-sharing decorator. `PayloadRedactor` decorators that wrap the package execution-scoped redactor should implement `Padosoft\LaravelFlow\Contracts\CurrentPayloadRedactorProvider` so multi-field repository writes can reuse one stable inner redactor without changing each JSON payload shape.

---

## Architecture

```
┌────────────────────┐     define / register      ┌─────────────────────┐
│ FlowDefinitionBuilder ──────────────────────────► FlowDefinition       │
└──────────┬─────────┘                             │  - name             │
           │                                       │  - requiredInputs   │
           │                                       │  - list<FlowStep>   │
           │                                       └──────────┬──────────┘
           │                                                  │
           │  Flow::execute / Flow::dryRun                    ▼
           ▼                                       ┌─────────────────────┐
   ┌──────────────────┐  iterate steps             │ FlowEngine          │
   │   FlowEngine     │ ───────────────────────────►   - definitions[]   │
   │  ::execute()     │                            │   - container DI    │
   └──────┬───────────┘                            │   - event dispatch  │
          │                                        └─────────┬───────────┘
          │ container->make(handlerFqcn)                     │
          ▼                                                  │
   ┌──────────────────┐                                      │
   │ FlowStepHandler  │ ──► FlowStepResult ─────────────────►│
   └──────────────────┘                                      │
          │ failure                                          │
          ▼                                                  │
   ┌──────────────────┐                                      │
   │ Compensation     │ walks backwards                      │
   │ ::reverse-order  │ ──► FlowCompensator::compensate()    │
   └──────────────────┘                                      │
                                                             ▼
                                                   ┌─────────────────────┐
                                                   │ FlowRun             │
                                                   │  - id (uuid v4)     │
                                                   │  - status           │
                                                   │  - failedStep       │
                                                   │  - compensated      │
                                                   │  - stepResults{}    │
                                                   │  - startedAt/finishedAt
                                                   └─────────────────────┘
```

Every box is one PHP class under `src/`. The engine path is still synchronous and in-memory by default; when persistence is enabled, runtime runs and steps are written to `flow_runs` and `flow_run_nodes` for non-dry-run executions. Audit transitions are written to `flow_audit` only for non-dry-run executions while persistence and `audit_trail_enabled` are both enabled. Dry-runs never write audit rows. `Flow::dispatch()` queues an after-commit `RunFlowJob` with per-dispatch locking, database queue coverage, and guarded Laravel retry/backoff metadata. `flow:replay` creates new linked runs from terminal persisted input, and `compensation_strategy=parallel` batches independent compensators through Laravel Concurrency.

### Public API surface (v1.0)

The package marks every class with `@api` (stable, SemVer-covered) or `@internal` (implementation detail, not covered by SemVer). Public surface:

- **Facade**: `Padosoft\LaravelFlow\Facades\Flow`.
- **Engine + DTOs**: `FlowEngine`, `FlowDefinitionBuilder`, `FlowDefinition`, `FlowStep`, `FlowExecutionOptions`, `FlowRun`, `FlowStepResult`, `FlowContext`, `IssuedApprovalToken`, `ApprovalGate`, `ApprovalTokenManager`, `WebhookDeliveryClient`, `WebhookDeliveryResult`.
- **Hooks**: `FlowStepHandler`, `FlowCompensator` interfaces.
- **Events**: every class under `Padosoft\LaravelFlow\Events\*`.
- **Exceptions**: every class under `Padosoft\LaravelFlow\Exceptions\*`.
- **Extension contracts**: every interface under `Padosoft\LaravelFlow\Contracts\*` (custom `FlowStore`, `RunRepository`, `RunNodeRepository`, `AuditRepository`, `ApprovalRepository`, `ApprovalDecisionRepository`, `ConditionalRunRepository`, `PayloadRedactor`, `CurrentPayloadRedactorProvider`, `RedactorAwareFlowStore`, `RedactorAwareApprovalRepository` implementations).
- **Dashboard contracts**: `FlowDashboardReadModel`, the read DTOs in `Padosoft\LaravelFlow\Dashboard\*`, and `DashboardActionAuthorizer` + the `DenyAllAuthorizer` / `AllowAllAuthorizer` bindings.

The `tests/Contract/PublicApiContractTest` testsuite pins the v1.0 surface so a follow-up patch cannot silently rename or remove an `@api` class, method, or constant. Internal namespaces (`Persistence`, `Models`, `Queue`, `Jobs`, `Console`) may change in any minor release; route consumers through the public contracts instead. See [`docs/UPGRADE.md`](docs/UPGRADE.md) for the full SemVer policy and upgrade chain.

### Companion dashboard

The package itself is headless — there is no embedded UI. The companion app `padosoft/padosoft-laravel-flow-dashboard` (separate repo) consumes the dashboard contracts via Composer path repository during development and from Packagist in production. The complete brief for an AI agent or human team building that app is at [`docs/DASHBOARD_APP_SPEC.md`](docs/DASHBOARD_APP_SPEC.md).

---

## AI vibe-coding pack

🚀 **Every Padosoft package ships with the same vibe-coding pack** — drop the `.claude/` directory into Claude Code or GitHub Copilot and you get:

- **Skills** under `.claude/skills/` — reviewer-validated playbooks for `copilot-pr-review-loop`, `pre-push-self-review`, `test-count-readme-sync`, and more.
- **Rules** under `.claude/rules/` — coding standards (type hints, early return, no debug in commits, code structure, naming conventions, PR workflow). For `laravel-flow`, repo-local rules define the Laravel 13 package baseline and PR workflow.
- **Agents** under `.claude/agents/` — pre-wired sub-agent definitions (`admin-interface-architect`, `playwright-enterprise-tester`).
- **Commands** under `.claude/commands/` — slash-command templates (`/create-job`, `/domain-scaffold`, `/playwright-tester`, `/pagespeed-review`).
- **Instructions** under `.claude/instructions/` — runtime safety guardrails (`testing-safety.md`).

The pack is the same baseline used across all `padosoft/*` repos. It is opt-in: delete `.claude/` if you don't use Claude Code or Copilot — nothing else depends on it.

---

## Testing — Default + Live

The default `phpunit` invocation runs only the offline `Unit` + `Architecture` testsuites and never makes a network call:

```bash
composer install
composer validate --strict --no-check-publish
composer format:test
composer analyse
composer test
```

The `Live` testsuite is **opt-in** and reserved for v0.2+ scenarios that need a real external dependency (queue worker, webhook receiver). Every Live test self-skips unless `LARAVEL_FLOW_LIVE=1` is set:

```bash
LARAVEL_FLOW_LIVE=1 vendor/bin/phpunit --testsuite Live
```

CI runs Pint (style), PHPStan (level 6), and the Unit + Architecture suites through Composer scripts on the PHP 8.3 / 8.4 / 8.5 × Laravel 13 matrix for pushes to `main` and PRs targeting `main` or `task/**`.

---

## Roadmap

| Version | Scope                                                                                                                                                                                                                                                              | Target            |
| ------- | -------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------- | ----------------- |
| v0.1    | In-memory engine, fluent builder, dry-run, reverse-order compensation, four audit event classes, business-impact field on results, Facade. Architecture test enforces standalone-agnostic.                                                                            | code complete     |
| v0.2    | Persistence core: `flow_runs` / `flow_steps` / `flow_audit` tables, synchronous engine writes, redacted payload storage, correlation/idempotency keys, terminal-run retention pruning, queued dispatch foundation with per-dispatch locking, database queue coverage, guarded Laravel-native retry/backoff metadata, `flow:replay` for terminal persisted runs, and opt-in parallel compensation for independent compensators. | Q3 2026           |
| v0.3    | Approval-gate primitive, hashed one-time approval-token issuance, persisted API flow resume/reject controls, CLI approval commands, and signed webhook outbox delivery now landed (`flow:approve`, `flow:reject`, `flow:deliver-webhooks` included).                                                                              | Q4 2026           |
| v1.0    | Package-side dashboard contracts (`FlowDashboardReadModel`, `DashboardActionAuthorizer`, `DenyAllAuthorizer` default), stable API marking, semver guarantee, migration helpers from Durable Workflow / Symfony Workflow, and companion app spec at `docs/DASHBOARD_APP_SPEC.md`.                                                                                                                                                                       | 2027              |

---

## Contributing

See [CONTRIBUTING.md](CONTRIBUTING.md). Community PRs target `main`; enterprise roadmap work uses the macro/subtask PR loop documented in `AGENTS.md`.

---

## Security

Report vulnerabilities privately to `lorenzo.padovani@padosoft.com` per [SECURITY.md](SECURITY.md). Operational guarantees the package enforces:

- **Approval tokens are SHA-256 hashed at rest.** The plain token is returned only on the immediate `FlowRun` at issuance time and is never recoverable from `flow_approvals`. The dashboard contract takes a token hash, not the plain value, so authorization can run without the secret.
- **JSON payload redaction.** `flow_runs.input/output/business_impact`, `flow_run_nodes.inputs/outputs/business_impact`, `flow_audit.payload`, and `flow_approvals.payload/actor` pass through the configured `PayloadRedactor` before storage. Default keys cover common secret-looking fields; the policy is configurable through `laravel-flow.persistence.redaction`. The dashboard read DTOs (`RunDetail`, `ApprovalSummary`) return whatever is stored — host apps that disable `persistence.redaction.enabled` MUST add their own redaction layer before rendering.
- **Webhook payload signing.** When `webhook.secret` is set, every outbox delivery carries `X-Laravel-Flow-Signature: t=<unix>,v1=<hmac-sha256>` so receivers can verify authenticity. Empty secret disables signing rather than emitting a bogus header.
- **Dashboard authorization is deny-by-default.** `DashboardActionAuthorizer` is bound to `DenyAllAuthorizer`. Production deployments MUST replace the binding with their own RBAC implementation. `AllowAllAuthorizer` is shipped explicitly for development and never registered automatically.
- **Append-only audit at runtime.** `flow_audit` rows cannot be updated or deleted via Eloquent `save()`/`delete()`. Bulk `update()` / `delete()` / `forceDelete()` are blocked by a custom Eloquent builder. The `flow:prune` retention command is the only supported deletion path and is documented as such.
- **Run-level locking.** `Flow::resume()` and `Flow::reject()` claim a per-run shared cache lock to serialize approval decisions. The process-local `array` cache store is rejected because it cannot synchronize across HTTP / queue workers.
- **No secrets in logs or error messages.** Engine text-redaction normalises common secret keys across snake_case / kebab-case / camelCase before persisting exception messages.

## Enterprise notes

The package is designed to live inside a Laravel application's process and database, not in a separate workflow service. That keeps the operational footprint small (no dedicated workflow cluster) at the cost of cross-language workflows and managed multi-region failover. If you need either, evaluate a managed durable-workflow runtime instead — see [`docs/MIGRATION_DURABLE.md`](docs/MIGRATION_DURABLE.md) for the trade-off table.

For teams adopting laravel-flow:

- Use macro branches and subtask PRs documented in `AGENTS.md`. Every PR requires GitHub Copilot Code Review plus the local Composer-script gates (`composer validate --strict --no-check-publish`, `composer format:test`, `composer analyse`, `composer test`).
- Bind a custom `DashboardActionAuthorizer` before exposing the dashboard read model to operators. The default `DenyAllAuthorizer` is intentional.
- Schedule `flow:prune` to bound `flow_audit` and `flow_webhook_outbox` growth. Retention is the only supported audit-deletion path.
- Schedule `flow:deliver-webhooks` (e.g. once a minute) when webhook delivery is enabled. The command is idempotent and uses lease-based row claims with a compare-and-set guard, so multiple concurrent workers are safe.
- Configure `queue.lock_store` to a shared atomic cache (`redis`, `memcached`, `database`, `dynamodb`) before enabling queued dispatch with multiple workers. The `array` store is accepted only on the `sync` queue driver and is rejected for approval decisions.
- Read [`docs/UPGRADE.md`](docs/UPGRADE.md) before bumping major versions; v1.0 marked the public-vs-internal contract and SemVer policy.

---

## License

[Apache-2.0](LICENSE).

Built by [Padosoft](https://padosoft.com) — part of the [v4.0 ecosystem](https://github.com/lopadova/AskMyDocs).
