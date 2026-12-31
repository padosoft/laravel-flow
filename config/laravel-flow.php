<?php

declare(strict_types=1);
use Padosoft\LaravelFlow\Approval\AllowTokenHolderApproverResolver;
use Padosoft\LaravelFlow\Conditions\InputPathFieldResolver;
use Padosoft\LaravelFlow\Context\NullContextResolver;

$queueLockSeconds = env('LARAVEL_FLOW_QUEUE_LOCK_SECONDS', 3600);
$queueLockRetrySeconds = env('LARAVEL_FLOW_QUEUE_LOCK_RETRY_SECONDS', 30);
$queueTries = env('LARAVEL_FLOW_QUEUE_TRIES', null);
$queueBackoffSeconds = env('LARAVEL_FLOW_QUEUE_BACKOFF_SECONDS', null);
$approvalTokenTtlMinutes = env('LARAVEL_FLOW_APPROVAL_TOKEN_TTL_MINUTES', 1440);
$webhookTimeoutSeconds = env('LARAVEL_FLOW_WEBHOOK_TIMEOUT_SECONDS', 5);
$webhookRetryBaseDelaySeconds = env('LARAVEL_FLOW_WEBHOOK_RETRY_BASE_DELAY_SECONDS', 30);
$webhookMaxAttempts = env('LARAVEL_FLOW_WEBHOOK_MAX_ATTEMPTS', 3);

return [

    /*
    |--------------------------------------------------------------------------
    | Persistence
    |--------------------------------------------------------------------------
    |
    | Persistence remains opt-in: the in-memory engine path still works with no
    | database writes. When enabled, synchronous engine runs are written to the
    | configured connection and common secret-looking payload keys are redacted
    | before JSON payloads are stored.
    |
    */
    'default_storage' => env('LARAVEL_FLOW_STORAGE', null),

    /*
    |--------------------------------------------------------------------------
    | Execution context (tenant)
    |--------------------------------------------------------------------------
    |
    | Class implementing Contracts\ExecutionContextResolver. capture() runs when
    | a run starts; restore() wraps every queued job, timer and retry so a
    | multi-tenant host switches to the right tenant BEFORE any query.
    |
    */
    'context_resolver' => NullContextResolver::class,

    /*
    |--------------------------------------------------------------------------
    | Run limits
    |--------------------------------------------------------------------------
    |
    | Defaults for FlowExecutionOptions::$maxSteps (nodes executed per run) and
    | $maxFanOut (items a single foreach/map node may fan out to). Null = no
    | limit. Options passed to a run win over these values; the effective
    | limits are stored on flow_runs.limits.
    |
    */
    'limits' => [
        'max_steps' => ($maxSteps = env('LARAVEL_FLOW_MAX_STEPS')) !== null ? (int) $maxSteps : null,
        'max_fan_out' => ($maxFanOut = env('LARAVEL_FLOW_MAX_FAN_OUT')) !== null ? (int) $maxFanOut : null,
    ],

    'persistence' => [
        'enabled' => env('LARAVEL_FLOW_PERSISTENCE_ENABLED', false),

        // owned (default): Flow 3.1 Eloquent tables and bindings.
        // embedded: host store, reentrant transactions, host approval gates.
        'mode' => env('LARAVEL_FLOW_PERSISTENCE_MODE', 'owned'),

        // Column stamped on Flow rows in embedded mode when the host still
        // uses the Flow tables. Idempotency is unique per tenant in that mode
        // after the dedicated migration.
        'tenant_key' => env('LARAVEL_FLOW_TENANT_KEY', 'org_id'),

        'redaction' => [
            'enabled' => env('LARAVEL_FLOW_REDACTION_ENABLED', true),
            'replacement' => env('LARAVEL_FLOW_REDACTION_REPLACEMENT', '[redacted]'),
            'keys' => [
                'api_key',
                'authorization',
                'password',
                'secret',
                'token',
            ],
        ],

        'retention' => [
            'days' => env('LARAVEL_FLOW_RETENTION_DAYS', null),
        ],
    ],

    // Optional Laravel connection whose database role has BYPASSRLS.
    // flow:resume-due-timers uses it for dueTimers() and findForSystem()
    // when embedded mode runs under PostgreSQL row security.
    'embedded' => [
        'system_connection' => env('LARAVEL_FLOW_SYSTEM_CONNECTION', null),
    ],

    /*
    |--------------------------------------------------------------------------
    | Queue execution
    |--------------------------------------------------------------------------
    |
    | Flow::dispatch() queues a RunFlowJob. Each queued job uses a per-dispatch
    | cache lock before executing so duplicate delivery cannot run the same
    | queued flow concurrently. Duplicate deliveries that find the lock held
    | are released for another attempt; duplicates that arrive after a run has
    | completed are acknowledged as no-ops. Set the lock TTL longer than the
    | expected maximum flow runtime; Laravel's portable lock contract cannot
    | renew it. The store must support shared Laravel atomic locks; the
    | process-local array store is accepted only when the queue driver is sync.
    | Optional tries/backoff values are normalized at dispatch time and captured
    | into the job payload so worker retry behavior is explicit and visible to
    | Laravel queue tooling. Because async workers retry the whole wrapper job,
    | retry policies that can re-run a flow are rejected until step-level retry
    | or replay semantics are available.
    |
    */
    'queue' => [
        'lock_store' => env('LARAVEL_FLOW_QUEUE_LOCK_STORE', null),
        'lock_seconds' => is_numeric($queueLockSeconds) && (int) $queueLockSeconds >= 1
            ? (int) $queueLockSeconds
            : 3600,
        'lock_retry_seconds' => is_numeric($queueLockRetrySeconds) && (int) $queueLockRetrySeconds >= 1
            ? (int) $queueLockRetrySeconds
            : 30,
        'tries' => $queueTries,
        'backoff_seconds' => $queueBackoffSeconds,
    ],

    /*
    |--------------------------------------------------------------------------
    | Approval gates
    |--------------------------------------------------------------------------
    |
    | Approval resume/reject tokens are generated as high-entropy one-time
    | secrets. Only their SHA-256 hashes are persisted in flow_approvals.
    |
    */
    'approval' => [
        'token_ttl_minutes' => is_numeric($approvalTokenTtlMinutes) && (int) $approvalTokenTtlMinutes >= 1
            ? (int) $approvalTokenTtlMinutes
            : 1440,
        // Who may decide a flow.approval gate (Contracts\ApproverResolver).
        // The default lets whoever holds the token decide, as in 2.x.
        'approver_resolver' => AllowTokenHolderApproverResolver::class,
        // Embedded mode: ApprovalGateResolver choosing a HostApprovalGate per node.
        'gate_resolver' => null,
    ],

    // flow.conditions: how a leaf's `field` is read (Contracts\ConditionFieldResolver).
    // The default reads a dotted path from the evaluated data.
    'conditions' => [
        'field_resolver' => InputPathFieldResolver::class,
    ],

    /*
    |--------------------------------------------------------------------------
    | Audit trail
    |--------------------------------------------------------------------------
    |
    | When true, normal-case transitions dispatch the matching Laravel event.
    | If persistence is enabled, events are emitted only after required audit
    | appends succeed. Persisted `flow_audit` rows require persistence to be
    | enabled, this flag to be true, and the execution to be non-dry-run.
    |
    */
    'audit_trail_enabled' => env('LARAVEL_FLOW_AUDIT_ENABLED', true),

    /*
    |--------------------------------------------------------------------------
    | Dry-run default
    |--------------------------------------------------------------------------
    |
    | When true, Flow::execute() with no explicit dry-run flag still simulates
    | (i.e. caller must opt INTO real persistence). Guard rail for staging
    | environments.
    |
    */
    'dry_run_default' => env('LARAVEL_FLOW_DRY_RUN_DEFAULT', false),

    /*
    |--------------------------------------------------------------------------
    | Graph run/node broadcasting (opt-in)
    |--------------------------------------------------------------------------
    |
    | When enabled, GRAPH engine run/node state transitions broadcast on a
    | private, per-run channel ("{channel_prefix}.run.{runId}"). The package
    | only EMITS — it never registers a channel authorization callback (the
    | host app's channels.php decides who may subscribe) and never requires a
    | specific broadcast driver (Reverb/Pusher/etc. is a host-app choice).
    | Disabled by default: zero broadcast dispatches, no dependency on a
    | configured broadcast connection. v1's linear-engine audit events
    | (FlowStepStarted, etc.) are unrelated and unaffected by this toggle.
    |
    */
    'broadcasting' => [
        'enabled' => env('LARAVEL_FLOW_BROADCASTING_ENABLED', false),
        'channel_prefix' => env('LARAVEL_FLOW_BROADCASTING_CHANNEL_PREFIX', 'laravel-flow'),
    ],

    /*
    |--------------------------------------------------------------------------
    | Webhook delivery outbox
    |--------------------------------------------------------------------------
    |
    | Signed webhook delivery is optional. Enable it when you want Laravel Flow
    | lifecycle events to be delivered outside the package boundary.
    |
    */
    'webhook' => [
        'enabled' => env('LARAVEL_FLOW_WEBHOOK_ENABLED', false),
        'url' => env('LARAVEL_FLOW_WEBHOOK_URL', ''),
        'secret' => env('LARAVEL_FLOW_WEBHOOK_SECRET', null),
        'retry_base_delay_seconds' => is_numeric($webhookRetryBaseDelaySeconds) && (int) $webhookRetryBaseDelaySeconds > 0
            ? (int) $webhookRetryBaseDelaySeconds
            : 30,
        'max_attempts' => is_numeric($webhookMaxAttempts) && (int) $webhookMaxAttempts > 0
            ? (int) $webhookMaxAttempts
            : 3,
        'timeout_seconds' => is_numeric($webhookTimeoutSeconds) && (int) $webhookTimeoutSeconds > 0
            ? (int) $webhookTimeoutSeconds
            : 5,
    ],

    /*
    |--------------------------------------------------------------------------
    | Step timeout (seconds)
    |--------------------------------------------------------------------------
    |
    | Reserved for v0.2 — when a step runs in a queued worker the wrapper job
    | will use this as its timeout. Currently informational only.
    |
    */
    'step_timeout_seconds' => (int) env('LARAVEL_FLOW_STEP_TIMEOUT', 300),

    /*
    |--------------------------------------------------------------------------
    | Compensation strategy metadata
    |--------------------------------------------------------------------------
    |
    | Supported values:
    | - reverse-order: default saga rollback, newest completed step first.
    | - parallel: batch independent compensators through Laravel Concurrency.
    |
    | Only use parallel when compensators are independent, idempotent, and safe
    | to run without reverse-order dependencies.
    |
    */
    'compensation_strategy' => env('LARAVEL_FLOW_COMPENSATION', 'reverse-order'),

    /*
    |--------------------------------------------------------------------------
    | Parallel compensation driver
    |--------------------------------------------------------------------------
    |
    | Used only when compensation_strategy is "parallel". Laravel's process
    | driver gives actual process-level parallelism; set "sync" in local tests
    | or when compensators must stay in the current PHP process.
    |
    */
    'compensation_parallel_driver' => env('LARAVEL_FLOW_COMPENSATION_PARALLEL_DRIVER', 'process'),

    /*
    |--------------------------------------------------------------------------
    | Node catalog (v2 graph engine)
    |--------------------------------------------------------------------------
    |
    | `handlers`: FlowNodeHandler class-strings registered at boot. On a
    | node-type collision, config handlers win over discovered classes.
    | `discovery`: PSR-4 roots scanned for #[FlowNode] handlers, e.g.
    |   ['path' => app_path('Flow/Nodes'), 'namespace' => 'App\\Flow\\Nodes'].
    | Scope roots tightly (every PHP file under a root is autoloaded during
    | the scan) and note discovery is fail-fast by design: one malformed
    | node class fails boot with InvalidNodeDefinitionException so broken
    | definitions surface in dev/CI, never silently at run time.
    |
    */
    'nodes' => [
        'handlers' => [],
        'discovery' => [],
    ],

    /*
    |--------------------------------------------------------------------------
    | Flow definitions (v2 graph engine)
    |--------------------------------------------------------------------------
    |
    | Optional HMAC-SHA256 signing for the versioned flow_definitions store,
    | mirroring the webhook secret pattern above: a null/blank secret disables
    | signing entirely, no separate enabled flag needed. When a secret is
    | configured, createDraft() signs the graph checksum and EVERY read
    | path (find/latest/versions/createDraft/publish/archive) recomputes
    | the checksum from the stored graph and verifies it against the
    | signature before returning, throwing DefinitionSignatureException on
    | mismatch or unreadable graph (e.g. columns edited outside the repo).
    | Turning signing off again is tolerant of already-signed rows: with no
    | secret configured, verification is skipped entirely.
    |
    | `persist_registered`: when true, FlowEngine::registerDefinition()
    | additionally compiles the registered v1 definition to a graph (see
    | FlowDefinition::toGraphDefinition()) and persists it as a
    | flow_definitions draft via DefinitionRepository::createDraft(),
    | skipping the write when the latest stored version already has the
    | same content checksum. Default off: registering a flow never writes
    | to the database unless you opt in, and DefinitionRepository is only
    | resolved from the container when this flag is true. Enabling it
    | requires the flow_definitions migration to be published and run;
    | otherwise registerDefinition() throws a package-level exception
    | instead of a raw database error.
    |
    */
    'definitions' => [
        'signing_secret' => env('LARAVEL_FLOW_DEFINITIONS_SIGNING_SECRET', null),
        'persist_registered' => env('LARAVEL_FLOW_DEFINITIONS_PERSIST_REGISTERED', false),
    ],

    /*
    |--------------------------------------------------------------------------
    | Graph executor (v2 graph engine)
    |--------------------------------------------------------------------------
    |
    | Runtime knobs for the event-driven graph executor (`Flow::runGraph()` /
    | `Flow::dispatchGraph()`, Macro C). These are inert for the v1 linear
    | engine, which keeps its own execution and step-timeout settings above;
    | they take effect only for graph runs. `lock_store` defaults to null
    | (fall back to the app's default cache store at execution time).
    |
    | `default_tries` / `default_backoff_seconds` / `node_timeout_seconds` back
    | a graph node's fallback #[Retry] policy when it declares none of its own
    | (see NodeExecutor / RetryPolicy). A node's own `config['retry']` still
    | overrides whichever base applies. Real per-node retry semantics: `tries`
    | clamps to a MINIMUM of 1 (a graph node never retries "unlimited" times,
    | unlike a Laravel job's `0 = unlimited`).
    |
    | `cache.*` is RESERVED and NOT YET READ anywhere — it is deliberately NOT
    | wired as a global default node-cache TTL: `#[Cacheable(ttl: null)]`'s
    | `null` already has a distinct, documented meaning ("never expires"), so
    | a global fallback here would silently reinterpret that as "expires
    | after N seconds", changing an opt-in node's caching semantics without
    | it declaring anything different. A future consumer of this block must
    | design around that, not treat it as an ordinary null-means-unset default.
    |
    */
    'executor' => [
        'coordinator_timeout_seconds' => (int) env('LARAVEL_FLOW_EXECUTOR_COORDINATOR_TIMEOUT', 120),
        'node_timeout_seconds' => (int) env('LARAVEL_FLOW_EXECUTOR_NODE_TIMEOUT', 300),
        // Interrupt a queued attempt of a node that declares its timeout
        // (Node\DeclaresTimeout) with SIGALRM (needs ext-pcntl). Off, without
        // pcntl, or for node_timeout_seconds / #[Retry(timeout:)], the timeout is
        // checked when the attempt returns (2.x). Either way the node ends `timed_out`.
        'preemptive_timeout' => (bool) env('LARAVEL_FLOW_EXECUTOR_PREEMPTIVE_TIMEOUT', true),
        // Queued-graph node lock. Null keys inherit the v1 `queue.*` lock config
        // (which itself falls back to cache.default / sane TTLs), so configuring
        // `queue.lock_store` covers queued graphs too; set these only to override.
        'lock_store' => env('LARAVEL_FLOW_EXECUTOR_LOCK_STORE', null),
        'lock_seconds' => ($executorLockSeconds = env('LARAVEL_FLOW_EXECUTOR_LOCK_SECONDS')) !== null ? (int) $executorLockSeconds : null,
        'lock_retry_seconds' => ($executorLockRetrySeconds = env('LARAVEL_FLOW_EXECUTOR_LOCK_RETRY_SECONDS')) !== null ? (int) $executorLockRetrySeconds : null,
        'default_tries' => (int) env('LARAVEL_FLOW_EXECUTOR_DEFAULT_TRIES', 1),
        'default_backoff_seconds' => (int) env('LARAVEL_FLOW_EXECUTOR_DEFAULT_BACKOFF', 0),
        // Timed pauses (NodeResult::pausedUntil(), e.g. a delay node).
        // max_inline_delay_seconds: the longest wait a SYNCHRONOUS run sleeps
        // inline; a longer wait fails the node — run the graph queued instead.
        // timer_max_job_delay_seconds: the longest single queue delay used to
        // resume a queued timer (900 = the SQS DelaySeconds ceiling); a longer
        // wait hops across several jobs. Schedule `flow:resume-due-timers`
        // every minute as the safety net (lost job / a driver that cannot delay).
        'max_inline_delay_seconds' => (int) env('LARAVEL_FLOW_EXECUTOR_MAX_INLINE_DELAY', 5),
        'timer_max_job_delay_seconds' => (int) env('LARAVEL_FLOW_EXECUTOR_TIMER_MAX_JOB_DELAY', 900),
        'queue' => env('LARAVEL_FLOW_EXECUTOR_QUEUE', null),
        'cache' => [
            'store' => env('LARAVEL_FLOW_EXECUTOR_CACHE_STORE', null),
            'ttl_seconds' => ($executorCacheTtl = env('LARAVEL_FLOW_EXECUTOR_CACHE_TTL')) !== null ? (int) $executorCacheTtl : null,
        ],
    ],

    /*
    |--------------------------------------------------------------------------
    | Repeat control node (3.3)
    |--------------------------------------------------------------------------
    |
    | Caps for `flow.repeat`. A graph cannot ask for more iterations or a
    | longer delay than these values. history_limit caps the optional compact
    | history list written to the node output.
    |
    */
    'repeat' => [
        'max_iterations' => (int) env('LARAVEL_FLOW_REPEAT_MAX_ITERATIONS', 100),
        'max_delay_seconds' => (int) env('LARAVEL_FLOW_REPEAT_MAX_DELAY', 86400),
        'history_limit' => (int) env('LARAVEL_FLOW_REPEAT_HISTORY_LIMIT', 50),
    ],

];
