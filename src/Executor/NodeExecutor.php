<?php

declare(strict_types=1);

namespace Padosoft\LaravelFlow\Executor;

use Closure;
use DateTimeImmutable;
use Illuminate\Database\ConnectionInterface;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Sleep;
use Padosoft\LaravelFlow\ApprovalTokenManager;
use Padosoft\LaravelFlow\Broadcasting\GraphProgressBroadcaster;
use Padosoft\LaravelFlow\Contracts\ApprovalGateResolver;
use Padosoft\LaravelFlow\Contracts\ApproverResolver;
use Padosoft\LaravelFlow\Contracts\FlowStore;
use Padosoft\LaravelFlow\Contracts\LockableFlowStore;
use Padosoft\LaravelFlow\Contracts\ManagesNodeTransactions;
use Padosoft\LaravelFlow\Contracts\PayloadRedactor;
use Padosoft\LaravelFlow\Embedded\EmbeddedMode;
use Padosoft\LaravelFlow\Exceptions\FlowExecutionException;
use Padosoft\LaravelFlow\Executor\Attributes\Retry;
use Padosoft\LaravelFlow\Executor\Nodes\ApprovalGateNode;
use Padosoft\LaravelFlow\Executor\State\NodeState;
use Padosoft\LaravelFlow\Graph\Connection;
use Padosoft\LaravelFlow\Graph\GraphNode;
use Padosoft\LaravelFlow\Node\AppliesExternalResult;
use Padosoft\LaravelFlow\Node\DeclaresExternalEffects;
use Padosoft\LaravelFlow\Node\DeclaresTimeout;
use Padosoft\LaravelFlow\Node\FlowNodeHandler;
use Padosoft\LaravelFlow\Node\NodeContext;
use Padosoft\LaravelFlow\Node\NodeResult;
use Padosoft\LaravelFlow\Persistence\ErrorMessageRedactor;
use Throwable;

/**
 * The single place a graph node is routed → validated → executed → persisted.
 * Both the synchronous {@see GraphRunner} and the queued {@see QueueGraphCoordinator}
 * go through here, so the two paths can never diverge. A routing/validation
 * failure short-circuits to `invalid_input` WITHOUT calling the handler; a
 * throwing handler is caught and mapped to `failed`. Persistence writes are
 * skipped entirely when `$store` is null (dry-run / persistence disabled), so
 * a dry run leaves zero rows.
 *
 * @api
 */
final class NodeExecutor
{
    /**
     * @param  Closure(): DateTimeImmutable  $clock
     */
    public function __construct(
        private readonly NodeResolver $resolver,
        private readonly InputRouter $router,
        private readonly Closure $clock,
        private readonly ?NodeCache $cache = null,
        private readonly ?ApprovalTokenManager $approvalTokens = null,
        private readonly ?ErrorMessageRedactor $errorMessageRedactor = null,
        private readonly ?PayloadRedactor $payloadRedactor = null,
        // Executor-wide retry fallback for a node with no #[Retry] attribute
        // (laravel-flow.executor.default_tries/default_backoff_seconds/
        // node_timeout_seconds). Null keeps the historical single-attempt,
        // no-timeout default (e.g. a bare unit-test executor).
        private readonly ?Retry $executorDefaultRetry = null,
        private readonly ?GraphProgressBroadcaster $progressBroadcaster = null,
        // Longest wait (seconds) a SYNCHRONOUS run will sleep inline for a
        // NodeResult::pausedUntil() node (laravel-flow.executor.
        // max_inline_delay_seconds). 0 = never sleep: any real wait fails the
        // node, telling the caller to run it queued.
        private readonly int $maxInlineDelaySeconds = 0,
        // Interrupt a QUEUED node attempt with SIGALRM when its timeout is up
        // (needs ext-pcntl; laravel-flow.executor.preemptive_timeout). Off, or
        // without pcntl, or on the synchronous runner, the timeout is checked
        // cooperatively when the attempt returns.
        private readonly bool $preemptiveTimeouts = true,
        private readonly ?GraphEvents $events = null,
        private readonly ?ApproverResolver $approverResolver = null,
    ) {}

    /** @var Closure(int): void|null */
    private ?Closure $sleeper = null;

    /**
     * Optional sleeper used by tests to observe execution at the moment a
     * retry backoff or an inline timer wait runs. Not a constructor argument,
     * so the positional signature stays stable.
     *
     * @param  Closure(int): void  $sleeper
     */
    public function withSleeper(Closure $sleeper): self
    {
        $this->sleeper = $sleeper;

        return $this;
    }

    /**
     * Sanitize an exception/violation message the SAME way v1 does
     * (`FlowEngine::safeErrorMessage()`) before it is ever persisted — an
     * error message is free-form prose that can embed a secret a handler's
     * structured `inputs`/`outputs` redaction would never see. Both redactor
     * dependencies are wired together (only when persistence is enabled, same
     * gate as `$cache`/`$approvalTokens` — there is nothing to protect when
     * `$store` is null and `persist()` writes nothing); a bare unit-test
     * executor built without them leaves the message as-is.
     */
    private function redactErrorMessage(?string $message): ?string
    {
        if ($message === null || $this->errorMessageRedactor === null || $this->payloadRedactor === null) {
            return $message;
        }

        return $this->errorMessageRedactor->redact($message, $this->payloadRedactor);
    }

    /**
     * @param  list<Connection>  $connectionsIntoNode
     * @param  array<string, array<string, mixed>>  $upstreamOutputs
     */
    public function execute(
        string $runId,
        string $definitionName,
        GraphNode $node,
        array $connectionsIntoNode,
        array $upstreamOutputs,
        bool $dryRun,
        int $sequence,
        ?FlowStore $store,
        bool $queued = false,
        ?RunScope $scope = null,
    ): NodeExecution {
        $startedAt = ($this->clock)();

        try {
            $resolved = $this->resolver->resolve($node);
        } catch (Throwable $e) {
            // A resolution failure (unknown/unbound handler, bad legacy config)
            // must not leave the run stuck `running` with no node row — record
            // it as a failed node, mirroring v1's handler-resolution behaviour.
            $finishedAt = ($this->clock)();
            $this->persist($store, $runId, $node, $sequence, NodeState::Failed, $dryRun, [
                'error_class' => $e::class,
                'error_message' => $this->redactErrorMessage($e->getMessage()),
                'dry_run_skipped' => false,
                'started_at' => $startedAt,
                'finished_at' => $finishedAt,
                'duration_ms' => $this->durationMs($startedAt, $finishedAt),
            ]);

            return $this->finished($runId, $node, $scope, new NodeExecution($node->id, NodeState::Failed, [], $e, errorMessage: $this->redactedOrNull($e->getMessage())), 0, $this->durationMs($startedAt, $finishedAt));
        }

        $routed = $this->router->route($resolved->definition, $node, $connectionsIntoNode, $upstreamOutputs);

        if (! $routed->valid) {
            $this->persist($store, $runId, $node, $sequence, NodeState::InvalidInput, $dryRun, [
                'handler' => $resolved->definition->handlerClass,
                'error_class' => $routed->violation !== null ? $routed->violation::class : null,
                'error_message' => $this->redactErrorMessage($routed->violation?->getMessage()),
                'dry_run_skipped' => false,
                'started_at' => $startedAt,
                'finished_at' => $startedAt,
                'duration_ms' => 0,
            ]);

            return $this->finished($runId, $node, $scope, new NodeExecution($node->id, NodeState::InvalidInput, [], $routed->violation, errorMessage: $this->redactedOrNull($routed->violation?->getMessage())), 0, 0);
        }

        $definition = $resolved->definition;
        $contentHash = null;

        // Content-hash cache: only for a #[Cacheable] node on a real persisted
        // run. $store is null on a dry run / when persistence is off, so the
        // cache is inert there (never read, never written).
        if ($this->cache !== null && $store !== null && ! $dryRun && $definition->cacheable !== null) {
            // Caching is an optional optimization: a cache-infrastructure failure
            // (missing table mid-upgrade, DB or JSON error) must never abort node
            // execution. On any failure, skip the cache for THIS node execution
            // ($contentHash stays null) and fall through to a normal handler run.
            $hit = null;

            try {
                $contentHash = $this->cache->hash($node->type, $routed->inputs, $node->config);
                $hit = $this->cache->get($contentHash);
            } catch (Throwable $e) {
                $contentHash = null;
                // Fail-safe, but not silent: an operator needs a signal that
                // caching stopped working (e.g. a missing table mid-upgrade),
                // otherwise it degrades invisibly. Log only the exception CLASS
                // and code — a QueryException message embeds the SQL + bound
                // params (the node payload), which must never reach the logs.
                Log::warning('laravel-flow: node cache read failed; running the node without cache.', [
                    'node_type' => $node->type,
                    'exception' => $e::class,
                    'code' => $e->getCode(),
                ]);
            }

            if ($hit !== null) {
                $finishedAt = ($this->clock)();
                $this->persist($store, $runId, $node, $sequence, NodeState::Succeeded, $dryRun, [
                    'handler' => $definition->handlerClass,
                    'attempts' => 0,
                    'inputs' => $routed->inputs,
                    'outputs' => $hit->outputs,
                    'business_impact' => $hit->businessImpact,
                    // Clear any error/backoff fields a PRIOR failed attempt on
                    // this same (run_id, node_id) row left behind — the upsert
                    // only writes provided keys, so a cache hit on a retry would
                    // otherwise persist a `succeeded` row with stale error data.
                    'error_class' => null,
                    'error_message' => null,
                    'available_at' => null,
                    'dry_run_skipped' => false,
                    'cache_hit' => $contentHash,
                    'started_at' => $startedAt,
                    'finished_at' => $finishedAt,
                    'duration_ms' => $this->durationMs($startedAt, $finishedAt),
                ]);

                return $this->finished($runId, $node, $scope, new NodeExecution($node->id, NodeState::Succeeded, $hit->outputs, null), 0, $this->durationMs($startedAt, $finishedAt));
            }
        }

        $context = new NodeContext(
            $runId,
            $definitionName,
            $node->id,
            $routed->inputs,
            $dryRun,
            $queued,
            $scope->runInput ?? [],
            $scope->executionContext ?? [],
            $scope->metadata ?? [],
            // Stable across a run and its retries: same root run, same node.
            hash('sha256', ($scope->rootRunId ?? $runId).'|'.$node->id),
            $scope?->maxFanOut,
        );
        // A node with no #[Retry] falls back to the executor-wide default
        // (laravel-flow.executor.default_tries/default_backoff_seconds/
        // node_timeout_seconds), not a hard-coded single-attempt/no-timeout
        // policy — so a deployment can protect every node by config alone
        // without every handler repeating #[Retry]. A node's own config['retry']
        // still overrides whichever base (attribute or executor default) applies.
        $policy = ($resolved->definition->retry ?? RetryPolicy::fromAttribute($this->executorDefaultRetry))->withConfig($this->configRetry($node));

        $attempts = 0;
        $availableAt = null;
        $external = $resolved->handler instanceof DeclaresExternalEffects;
        $commitHandlerWithRow = $this->embedded() && $store !== null && ! $dryRun && ! $external;
        $flowStoreFallback = $commitHandlerWithRow && ! $store instanceof ManagesNodeTransactions;
        $heldTransaction = false;
        $hostTransactionOpen = $this->embedded() && ! $dryRun && $this->storeTransactionLevel($store) > 0;

        if ($external && $this->embedded() && ! $dryRun) {
            $this->assertNoOpenStoreTransaction($store);
        }

        $run = function () use (
            $runId,
            $definitionName,
            $node,
            $sequence,
            $store,
            $dryRun,
            $scope,
            $resolved,
            $routed,
            $definition,
            $context,
            $policy,
            $startedAt,
            $contentHash,
            $queued,
            $commitHandlerWithRow,
            $flowStoreFallback,
            $external,
            $hostTransactionOpen,
            &$attempts,
            &$availableAt,
            &$heldTransaction,
        ): NodeExecution {
            while (true) {
                $attemptStartedAt = ($this->clock)();
                $attempts++;
                if ($commitHandlerWithRow && $store instanceof ManagesNodeTransactions) {
                    $this->beginStoreTransaction($store);
                    $heldTransaction = true;
                    $result = $this->runAttempt($resolved->handler, $context, $this->timeoutFor($resolved->handler, $policy), $attemptStartedAt);

                    if (! $result->success && ! $result->paused && ! $result->dryRunSkipped) {
                        $this->rollBackStoreTransaction($store);
                        $heldTransaction = false;
                    }
                } elseif ($flowStoreFallback && $store !== null) {
                    try {
                        $result = $store->transaction(function () use ($resolved, $context, $policy, $attemptStartedAt): NodeResult {
                            $result = $this->runAttempt($resolved->handler, $context, $this->timeoutFor($resolved->handler, $policy), $attemptStartedAt);

                            if (! $result->success && ! $result->paused && ! $result->dryRunSkipped) {
                                throw new NodeAttemptException($result);
                            }

                            return $result;
                        });
                    } catch (NodeAttemptException $e) {
                        $result = $e->result;
                    }

                    if (! $result instanceof NodeResult) {
                        throw new FlowExecutionException('Embedded node attempt did not return a result.');
                    }
                } else {
                    $result = $this->runAttempt($resolved->handler, $context, $this->timeoutFor($resolved->handler, $policy), $attemptStartedAt);
                }

                // A success/paused/skipped attempt, or an exhausted retry budget,
                // is terminal. `Failed -> Running` retry re-entry stays inline.
                if ($result->success || $result->paused || $result->dryRunSkipped) {
                    $state = $this->stateFor($result);

                    break;
                }

                if ($policy->isExhausted($attempts)) {
                    // Dead-letter only when a real retry budget (tries > 1) was
                    // exhausted; a single-attempt node that fails is just Failed.
                    $state = $policy->tries() > 1 && ! $result->error instanceof NodeTimeoutException
                        ? NodeState::DeadLetter
                        : $this->stateFor($result);

                    break;
                }

                // The delay before the Nth retry uses the Nth backoff entry: after
                // $attempts failures the upcoming retry is number $attempts, so the
                // first retry (list index 0) is backoffForAttempt($attempts).
                $backoff = $policy->backoffForAttempt($attempts);
                $availableAt = ($this->clock)()->modify("+{$backoff} seconds");

                // A dry run must not delay the process (no executor-driven side
                // effects); it still records the computed schedule.
                if (! $dryRun) {
                    if ($flowStoreFallback && $backoff > 0) {
                        throw new FlowExecutionException('A FlowStore-only embedded store cannot wait before a retry. Implement ManagesNodeTransactions to keep retry backoff outside the node transaction.');
                    }

                    if ($hostTransactionOpen && $backoff > 0) {
                        throw new FlowExecutionException('A retry backoff cannot sleep while the host transaction is open. Close the host transaction, then retry the node.');
                    }

                    $this->sleepSeconds($backoff);
                }
            }

            $finishedAt = ($this->clock)();

            // Branching (NodeResult::branch()): only a SUCCEEDED node can activate
            // ports. Every activated port must be declared on the node (an
            // undeclared key is a handler bug — fail it rather than silently kill
            // a branch), and outputs of inactive ports are dropped so persisted
            // rows, downstream routing and forensic replay all see the same map.
            $activePorts = null;

            if ($state === NodeState::Succeeded && $result->activePorts !== null) {
                $undeclared = array_values(array_filter(
                    $result->activePorts,
                    static fn (string $port): bool => $definition->output($port) === null,
                ));

                if ($undeclared !== []) {
                    $result = NodeResult::failed(new FlowExecutionException(sprintf(
                        'Node [%s] activated undeclared output port(s) [%s].',
                        $node->id,
                        implode(', ', $undeclared),
                    )));
                    $state = NodeState::Failed;
                } else {
                    $activePorts = $result->activePorts;
                    $result = NodeResult::branch(
                        array_intersect_key($result->outputs, array_flip($activePorts)),
                        $activePorts,
                        $result->businessImpact,
                    );
                }
            }

            // Timed pause (NodeResult::pausedUntil()): the engine, not an external
            // decision, resumes the node. Due already or a dry run -> complete now;
            // queued -> stay Paused with a persisted resume time (a delayed job
            // resumes it, no worker sleeps); synchronous -> sleep inline within the
            // configured cap, otherwise fail with an actionable message.
            $resumeAt = null;
            $timed = false;

            while ($state === NodeState::Paused && $result->resumeAt !== null) {
                // Remember that this result was a timed pause even when it is converted
                // to a success below: it must never reach the node cache (a hit would
                // serve an immediate success, skipping the handler and the delay).
                $timed = true;
                $remaining = $result->resumeAt->getTimestamp() - ($this->clock)()->getTimestamp();

                if ($dryRun || $remaining <= 0) {
                    if ($node->type === 'flow.repeat' && ! $dryRun) {
                        $result = $this->runAttempt($resolved->handler, $context, $this->timeoutFor($resolved->handler, $policy), ($this->clock)());
                        $state = $this->stateFor($result);

                        continue;
                    }

                    $state = NodeState::Succeeded;
                    $result = NodeResult::success($result->outputs, $result->businessImpact);

                    break;
                }

                if ($queued) {
                    $resumeAt = $result->resumeAt;

                    break;
                }

                if ($remaining <= $this->maxInlineDelaySeconds) {
                    if ($flowStoreFallback) {
                        throw new FlowExecutionException('A FlowStore-only embedded store cannot sleep inline for a timer. Implement ManagesNodeTransactions, or run the graph queued.');
                    }

                    if ($hostTransactionOpen) {
                        throw new FlowExecutionException('An inline timer sleep cannot run while the host transaction is open. Close the host transaction, or run the graph queued.');
                    }

                    if ($heldTransaction && $store !== null) {
                        $this->commitStoreTransaction($store);
                        $heldTransaction = false;
                    }

                    $this->sleepSeconds($remaining);
                    // The node completes AFTER the wait, so its finish time and
                    // duration must include it (both were captured before the sleep).
                    $finishedAt = ($this->clock)();

                    if ($node->type === 'flow.repeat') {
                        $result = $this->runAttempt($resolved->handler, $context, $this->timeoutFor($resolved->handler, $policy), $finishedAt);
                        $state = $this->stateFor($result);

                        continue;
                    }

                    $state = NodeState::Succeeded;
                    $result = NodeResult::success($result->outputs, $result->businessImpact);

                    break;
                }

                $result = NodeResult::failed(new FlowExecutionException(sprintf(
                    'Node [%s] must wait %d s, more than the %d s a synchronous run sleeps (laravel-flow.executor.max_inline_delay_seconds); run the graph queued (Flow::dispatchGraph) or raise the limit.',
                    $node->id,
                    $remaining,
                    $this->maxInlineDelaySeconds,
                )));
                $state = NodeState::Failed;

                break;
            }

            // Approval token issuance is owned by the EXECUTOR, not the node —
            // mirrors v1, where FlowEngine (not the ApprovalGate step) detects a
            // paused ApprovalGate::class result and issues the token. Hash-only
            // storage: the plain token returned here is never persisted, only
            // available to this call's caller for the duration of this request.
            // Issued BEFORE persist()/broadcast below: a NodeTransitioned(paused)
            // listener may immediately query for the pending approval record, so
            // the token must already exist by the time that event is observable —
            // never announce a pause before the thing it is pausing FOR exists.
            $issuedApprovalToken = null;
            /** @var list<array{type: string, id: string}> $approvers */
            $approvers = [];

            if ($state === NodeState::Paused
                && $store !== null
                && $resolved->definition->handlerClass === ApprovalGateNode::class
            ) {
                if ($this->embedded() && $this->approvalGates() !== null) {
                    $gate = $this->approvalGates()->resolve($node->type, $node->id, $node->config);
                    $gateId = $gate->request($runId, $node->id, [
                        'definition_name' => $definitionName,
                        'node_id' => $node->id,
                        'inputs' => $routed->inputs,
                        'config' => $node->config,
                    ]);
                    $result = NodeResult::paused(['host_gate_id' => $gateId]);
                } elseif ($this->approvalTokens !== null) {
                    try {
                        $approvers = $this->approverResolver?->approversFor($runId, $node->id, $node->config) ?? [];
                        $issuedApprovalToken = $this->approvalTokens->issue($runId, $node->id, [
                            'definition_name' => $definitionName,
                            'node_id' => $node->id,
                        ], $approvers);
                    } catch (Throwable $e) {
                        // The node itself already paused successfully — an
                        // approval-infrastructure failure must not fail it. Log only
                        // the exception CLASS and code — never the message, which for
                        // a QueryException embeds the SQL + bound params (the
                        // approval payload) — so a broken approval backend does not
                        // degrade invisibly, same discipline as the cache write below.
                        Log::warning('laravel-flow: approval token issuance failed; the node paused without an issuable token.', [
                            'node_type' => $node->type,
                            'exception' => $e::class,
                            'code' => $e->getCode(),
                        ]);
                    }
                }
            }

            if ($heldTransaction && $store !== null && ! $this->storeTransactionOpen($store)) {
                $this->beginStoreTransaction($store);
            }

            $writeNode = function () use ($store, $runId, $node, $sequence, &$state, $dryRun, $resolved, $context, $routed, $attempts, $availableAt, $startedAt, $finishedAt, $activePorts, &$resumeAt, $external, &$result): void {
                if ($external && $result->success && ! $result->paused && $resolved->handler instanceof AppliesExternalResult && ! $dryRun) {
                    $result = $resolved->handler->apply($context, $result);
                    $state = $this->stateFor($result);
                }

                // On the sync queue a child can finish before this persist.
                // The join may already have completed the repeat or opened a
                // delay; do not clobber that durable state with the stale pause.
                if ($store !== null && $node->type === 'flow.repeat' && $state === NodeState::Paused) {
                    foreach ($store->runNodes()->forRun($runId) as $row) {
                        if ($row->node_id !== $node->id) {
                            continue;
                        }

                        $rowState = NodeState::tryFrom((string) $row->status);
                        $outputs = is_array($row->outputs) ? $row->outputs : [];

                        if ($rowState === NodeState::Succeeded || $rowState === NodeState::Failed) {
                            $state = $rowState;
                            $result = $rowState === NodeState::Succeeded
                                ? NodeResult::success($outputs)
                                : NodeResult::failed(new FlowExecutionException((string) ($row->error_message ?? 'flow.repeat failed.')));

                            return;
                        }

                        if (($outputs['phase'] ?? null) === 'delay' && $row->resume_at !== null) {
                            $dueAt = DateTimeImmutable::createFromInterface($row->resume_at);

                            // Only a still-future delay written by the join
                            // must survive this persist. A due delay that was
                            // reopened must be allowed to pause for the child.
                            if ($dueAt > ($this->clock)()) {
                                $resumeAt = $dueAt;
                                $result = NodeResult::pausedUntil($resumeAt, $outputs);
                                $state = NodeState::Paused;
                            }
                        }

                        break;
                    }
                }

                $this->persist($store, $runId, $node, $sequence, $state, $dryRun, [
                    'handler' => $resolved->definition->handlerClass,
                    'attempts' => $attempts,
                    'inputs' => $routed->inputs,
                    'outputs' => $result->success ? $result->outputs : null,
                    'business_impact' => $result->businessImpact,
                    'error_class' => $result->error instanceof Throwable ? $result->error::class : null,
                    'error_message' => $this->redactErrorMessage($result->error?->getMessage()),
                    'dry_run_skipped' => $result->dryRunSkipped,
                    'available_at' => $availableAt,
                    'started_at' => $startedAt,
                    'finished_at' => $finishedAt,
                    'duration_ms' => $this->durationMs($startedAt, $finishedAt),
                    // Only a branching node writes the column, so every other row is
                    // byte-identical to before and an unmigrated database keeps working.
                    ...($activePorts !== null ? ['active_ports' => $activePorts] : []),
                    // A timer pause writes resume_at. flow.repeat must also
                    // CLEAR it on a non-delay pause: a leftover expired
                    // resume_at would make the sweeper reopen the node while
                    // a child is still running or paused.
                    ...($node->type === 'flow.repeat'
                        ? ['resume_at' => $resumeAt]
                        : ($resumeAt !== null ? ['resume_at' => $resumeAt] : [])),
                ]);
            };

            if ($external && $this->embedded() && $store !== null && ! $dryRun) {
                $store->transaction($writeNode);
            } else {
                $writeNode();
            }

            // Announced after the paused row is durable (the token already exists).
            if ($issuedApprovalToken !== null) {
                $this->events?->approvalRequested($runId, $node->id, $approvers, $issuedApprovalToken->expiresAt);
            }

            // Populate the cache after a fresh success (redaction gate + skip-on-
            // divergence enforced inside NodeCache::put()). Best-effort: a failed
            // cache write must not fail a node whose handler already succeeded.
            // A paused result carries `success === true` too (it awaits external
            // input); its partial outputs must NEVER be cached, or a later hit would
            // be served as a completed `succeeded`, silently skipping the pause.
            // A branch result is never cached either: a cache hit replays outputs
            // only, so it could not carry which ports were activated. Nor is a timed
            // pause, even one already completed inline (see $timed above).
            if ($contentHash !== null && $this->cache !== null && $definition->cacheable !== null && $result->success && ! $result->paused && $activePorts === null && ! $timed) {
                try {
                    $this->cache->put($contentHash, $node->type, $result->outputs, $result->businessImpact, $definition->cacheable->ttl);
                } catch (Throwable $e) {
                    // Optional optimization: a write failure never fails a node whose
                    // handler already succeeded, but log it (exception CLASS + code
                    // only — never the message, which for a QueryException embeds the
                    // SQL + bound params, i.e. the node payload) so a broken cache
                    // does not degrade invisibly.
                    Log::warning('laravel-flow: node cache write failed; the node succeeded without caching its output.', [
                        'node_type' => $node->type,
                        'exception' => $e::class,
                        'code' => $e->getCode(),
                    ]);
                }
            }

            $execution = $this->finished(
                $runId,
                $node,
                $scope,
                new NodeExecution($node->id, $state, $result->success ? $result->outputs : [], $result->error, $issuedApprovalToken, $activePorts, $resumeAt, $this->redactedOrNull($result->error?->getMessage())),
                $attempts,
                $this->durationMs($startedAt, $finishedAt),
            );

            if ($heldTransaction && $store !== null) {
                $this->commitStoreTransaction($store);
                $heldTransaction = false;
            }

            return $execution;
        };

        try {
            if ($flowStoreFallback && $store !== null) {
                $execution = $store->transaction($run);

                if (! $execution instanceof NodeExecution) {
                    throw new FlowExecutionException('Embedded node execution did not return a node execution.');
                }

                return $execution;
            }

            return $run();
        } catch (Throwable $e) {
            if ($heldTransaction && $store !== null) {
                $this->rollBackStoreTransaction($store);
                $heldTransaction = false;
            }

            if (! $commitHandlerWithRow || $store === null || $e instanceof FlowExecutionException) {
                throw $e;
            }

            $finishedAt = ($this->clock)();
            $this->persist($store, $runId, $node, $sequence, NodeState::Failed, $dryRun, [
                'handler' => $resolved->definition->handlerClass,
                'attempts' => max(1, $attempts),
                'inputs' => $routed->inputs,
                'error_class' => $e::class,
                'error_message' => $this->redactErrorMessage($e->getMessage()),
                'dry_run_skipped' => false,
                'started_at' => $startedAt,
                'finished_at' => $finishedAt,
                'duration_ms' => $this->durationMs($startedAt, $finishedAt),
            ]);

            return $this->finished($runId, $node, $scope, new NodeExecution($node->id, NodeState::Failed, [], $e, errorMessage: $this->redactedOrNull($e->getMessage())), max(1, $attempts), $this->durationMs($startedAt, $finishedAt));
        }
    }

    /**
     * The redacted message for events, or null when no redactor is wired
     * (persistence disabled) — an unredacted message never leaves the executor.
     */
    private function redactedOrNull(?string $message): ?string
    {
        if ($message === null || $this->errorMessageRedactor === null || $this->payloadRedactor === null) {
            return null;
        }

        return $this->errorMessageRedactor->redact($message, $this->payloadRedactor);
    }

    /**
     * Announce a terminal node transition AFTER its row was written (each
     * caller persists first), then hand the execution back.
     */
    private function finished(string $runId, GraphNode $node, ?RunScope $scope, NodeExecution $execution, int $attempts, ?int $durationMs): NodeExecution
    {
        $this->events?->nodeFinished(
            $runId,
            $node->id,
            $node->type,
            $scope->metadata ?? [],
            $execution->state,
            $attempts,
            $durationMs,
            $execution->error,
            $execution->errorMessage,
        );

        return $execution;
    }

    /**
     * Effective per-attempt timeout in seconds (0 = none):
     * {@see DeclaresTimeout} > config.retry.timeout > #[Retry(timeout:)] >
     * executor.node_timeout_seconds (the last three are already merged into
     * the policy).
     */
    private function timeoutFor(FlowNodeHandler $handler, RetryPolicy $policy): int
    {
        if ($handler instanceof DeclaresTimeout) {
            return max(0, $handler->timeoutSeconds());
        }

        return $policy->timeout();
    }

    /**
     * Run one attempt. A throwing handler becomes a failed result. A queued
     * attempt of a node that DECLARES its timeout ({@see DeclaresTimeout}) is
     * interrupted by SIGALRM when pcntl is available (a config/#[Retry]
     * timeout keeps the 2.x cooperative check); otherwise a successful attempt that overran the timeout is
     * turned into a failure after the fact (cooperative check).
     */
    private function runAttempt(FlowNodeHandler $handler, NodeContext $context, int $timeout, DateTimeImmutable $attemptStartedAt): NodeResult
    {
        if ($timeout > 0 && $context->queued && $this->preemptiveTimeouts && $handler instanceof DeclaresTimeout && function_exists('pcntl_alarm') && function_exists('pcntl_signal_get_handler')) {
            return $this->runWithAlarm($handler, $context, $timeout);
        }

        try {
            $result = $handler->execute($context);
        } catch (Throwable $e) {
            return NodeResult::failed($e);
        }

        if ($timeout > 0 && $result->success) {
            $elapsed = (float) ($this->clock)()->format('U.u') - (float) $attemptStartedAt->format('U.u');

            if ($elapsed > $timeout) {
                return NodeResult::failed(new NodeTimeoutException($timeout));
            }
        }

        return $result;
    }

    /**
     * Preemptive timeout. The queue worker already uses SIGALRM for its own
     * `--timeout`: its handler and remaining alarm are saved, the alarm is
     * armed for whichever deadline comes first, and both are put back in
     * `finally` (the worker's alarm minus the time spent here). When the
     * worker's deadline is the earlier one, its own handler is invoked.
     */
    /**
     * Hand a signal on to a previously installed handler (e.g. the queue
     * worker's own timeout handler), which receives the signal number and info.
     *
     * @param  callable(int, mixed): mixed  $handler
     */
    private static function forwardSignal(callable $handler, int $signal, mixed $info): void
    {
        $handler($signal, $info);
    }

    private function runWithAlarm(FlowNodeHandler $handler, NodeContext $context, int $timeout): NodeResult
    {
        $previousHandler = pcntl_signal_get_handler(SIGALRM);
        $previousAsync = pcntl_async_signals(true);
        $previousAlarm = pcntl_alarm(0);
        $startedAt = hrtime(true);
        $workerFirst = $previousAlarm > 0 && $previousAlarm < $timeout;

        $workerPending = $workerFirst;

        pcntl_signal(SIGALRM, static function (int $signal, mixed $info = null) use ($timeout, $startedAt, $previousHandler, &$workerPending): void {
            if ($workerPending) {
                // The worker's deadline came first: let its handler act, then
                // arm the rest of this node's own timeout.
                $workerPending = false;

                if (is_callable($previousHandler)) {
                    self::forwardSignal($previousHandler, $signal, $info);
                }

                $elapsed = (int) floor((hrtime(true) - $startedAt) / 1_000_000_000);
                pcntl_alarm(max(1, $timeout - $elapsed));

                return;
            }

            throw new NodeTimeoutException($timeout);
        });
        pcntl_alarm($workerFirst ? $previousAlarm : $timeout);

        try {
            return $handler->execute($context);
        } catch (Throwable $e) {
            return NodeResult::failed($e);
        } finally {
            pcntl_alarm(0);
            pcntl_signal(SIGALRM, $previousHandler);
            pcntl_async_signals($previousAsync);

            // Re-arm the worker's alarm with what is left of it, unless it
            // already fired (and its handler ran) while this node was running.
            if ($previousAlarm > 0 && (! $workerFirst || $workerPending)) {
                $elapsed = (int) floor((hrtime(true) - $startedAt) / 1_000_000_000);
                pcntl_alarm(max(1, $previousAlarm - $elapsed));
            }
        }
    }

    /**
     * @return array<string, mixed>
     */
    private function configRetry(GraphNode $node): array
    {
        $retry = $node->config['retry'] ?? [];

        return is_array($retry) ? $retry : [];
    }

    private function stateFor(NodeResult $result): NodeState
    {
        if ($result->paused) {
            return NodeState::Paused;
        }

        if (! $result->success) {
            return $result->error instanceof NodeTimeoutException ? NodeState::TimedOut : NodeState::Failed;
        }

        return $result->dryRunSkipped ? NodeState::Skipped : NodeState::Succeeded;
    }

    /**
     * @param  array<string, mixed>  $attributes
     */
    private function persist(?FlowStore $store, string $runId, GraphNode $node, int $sequence, NodeState $state, bool $dryRun, array $attributes): void
    {
        // Persist FIRST, broadcast SECOND: durable state must land before it is
        // announced. GraphProgressBroadcaster already catches every Throwable
        // internally (broadcasting is best-effort, same discipline as the node
        // cache / approval token issuance below), so this ordering is defense
        // in depth on top of that, not the only thing preventing a broadcast
        // failure from rewinding executor state.
        if ($store !== null) {
            $write = static function () use ($store, $runId, $node, $sequence, $state, $attributes): void {
                $store->runNodes()->createOrUpdate($runId, $node->id, [
                    'node_type' => $node->type,
                    'sequence' => $sequence,
                    'status' => $state->value,
                    ...$attributes,
                ]);
            };

            if ($this->embedded()) {
                $store->transaction($write);
            } else {
                $write();
            }
        }

        // Broadcasting is decoupled from persistence: a run id/node id/state
        // are known regardless of whether $store is null (persistence disabled
        // still executes real nodes), so a broadcast-enabled deployment gets
        // live progress even without opting into persistence. A dry run is the
        // one case that stays silent — it is a simulation with zero externally
        // observable side effects, and broadcasting a fake transition would
        // violate that contract.
        if (! $dryRun && $this->progressBroadcaster !== null) {
            $this->progressBroadcaster->nodeTransitioned($runId, $node->id, $node->type, $state, $sequence);
        }
    }

    private function durationMs(DateTimeImmutable $startedAt, DateTimeImmutable $finishedAt): int
    {
        return (int) round(((float) $finishedAt->format('U.u') - (float) $startedAt->format('U.u')) * 1000);
    }

    private function assertNoOpenStoreTransaction(?FlowStore $store): void
    {
        if ($this->storeTransactionLevel($store) > 0) {
            throw new FlowExecutionException('A node that declares external effects cannot run while the host transaction is open. Close the host transaction, call the node, then reopen.');
        }
    }

    private function beginStoreTransaction(FlowStore $store): void
    {
        if ($store instanceof ManagesNodeTransactions) {
            $store->beginNodeTransaction();

            return;
        }

        $this->storeConnection($store)->beginTransaction();
    }

    private function commitStoreTransaction(FlowStore $store): void
    {
        if ($store instanceof ManagesNodeTransactions) {
            $store->commitNodeTransaction();

            return;
        }

        $this->storeConnection($store)->commit();
    }

    private function rollBackStoreTransaction(FlowStore $store): void
    {
        if ($store instanceof ManagesNodeTransactions) {
            $store->rollBackNodeTransaction();

            return;
        }

        $connection = $this->storeConnection($store);

        if ($connection->transactionLevel() > 0) {
            $connection->rollBack();
        }
    }

    private function storeTransactionOpen(FlowStore $store): bool
    {
        return $this->storeTransactionLevel($store) > 0;
    }

    private function storeTransactionLevel(?FlowStore $store): int
    {
        if ($store instanceof ManagesNodeTransactions) {
            return $store->nodeTransactionLevel();
        }

        return $this->storeConnection($store)->transactionLevel();
    }

    private function sleepSeconds(int $seconds): void
    {
        if ($this->sleeper !== null) {
            ($this->sleeper)($seconds);

            return;
        }

        Sleep::for($seconds)->seconds();
    }

    private function storeConnection(?FlowStore $store): ConnectionInterface
    {
        $name = $store instanceof LockableFlowStore ? $store->connectionName() : null;

        return DB::connection($name);
    }

    private function embedded(): bool
    {
        try {
            return EmbeddedMode::isEmbedded();
        } catch (Throwable) {
            return false;
        }
    }

    private function approvalGates(): ?ApprovalGateResolver
    {
        try {
            $resolver = app(ApprovalGateResolver::class);

            return $resolver instanceof ApprovalGateResolver ? $resolver : null;
        } catch (Throwable) {
            return null;
        }
    }
}
