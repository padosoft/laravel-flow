<?php

declare(strict_types=1);

namespace Padosoft\LaravelFlow\Executor;

use Closure;
use DateTimeImmutable;
use Illuminate\Contracts\Bus\Dispatcher as BusDispatcher;
use Illuminate\Database\ConnectionInterface;
use Illuminate\Database\ConnectionResolverInterface;
use Padosoft\LaravelFlow\Broadcasting\GraphProgressBroadcaster;
use Padosoft\LaravelFlow\Contracts\BranchAwareRunNodeRepository;
use Padosoft\LaravelFlow\Contracts\FlowStore;
use Padosoft\LaravelFlow\Contracts\LockableFlowStore;
use Padosoft\LaravelFlow\Exceptions\FlowLimitExceededException;
use Padosoft\LaravelFlow\Executor\Jobs\CoordinatorJob;
use Padosoft\LaravelFlow\Executor\State\NodeState;
use Padosoft\LaravelFlow\Executor\State\RunState;
use Padosoft\LaravelFlow\FlowExecutionOptions;
use Padosoft\LaravelFlow\Graph\GraphDefinition;
use Padosoft\LaravelFlow\Graph\GraphSerializer;

/**
 * Drives a queued graph run. {@see self::start()} creates the run row and
 * pre-seeds one `pending` node row per graph node (so the compare-and-set claim
 * has a row to flip). {@see self::advance()} runs one advancement pass — inside
 * a `flow_runs` row lock that serializes concurrent coordinators — resolving
 * readiness, marking newly-poisoned nodes `blocked`, and atomically claiming
 * each ready node (`pending` -> `running`). Only the claim winner's node id is
 * returned, so a caller dispatches a node job at most once even under duplicate
 * coordinator delivery. When every node is terminal the run is finalized (roll
 * up {@see RunState}); a blocked/failed run finalizes rather than hanging.
 *
 * Node execution itself and job dispatch live in the {@see CoordinatorJob}
 * / {@see Jobs\NodeJob} pair, which share the synchronous {@see GraphRunner}'s
 * {@see NodeExecutor} seam so the queued and synchronous paths cannot diverge.
 *
 * @internal
 */
final class QueueGraphCoordinator
{
    /**
     * @param  Closure(): DateTimeImmutable  $clock
     */
    public function __construct(
        private readonly ConnectionResolverInterface $connections,
        private readonly FlowStore $store,
        private readonly ReadinessResolver $readiness,
        private readonly Closure $clock,
        private readonly ?string $connectionName = null,
        private readonly ?JoinCoordinator $join = null,
        private readonly ?BusDispatcher $bus = null,
        private readonly ?string $queue = null,
        private readonly ?string $lockStore = null,
        private readonly int $lockSeconds = 3600,
        private readonly int $lockRetrySeconds = 30,
        private readonly ?GraphSaga $saga = null,
        private readonly string $compensationStrategy = GraphSaga::STRATEGY_REVERSE_ORDER,
        private readonly ?GraphProgressBroadcaster $progressBroadcaster = null,
        private readonly ?GraphEvents $events = null,
    ) {}

    /**
     * Create the run and pre-seed a `pending` row for every node. Returns the
     * new run id. Run row and node rows commit together so a coordinator that
     * starts advancing (after commit) always sees a complete pending graph.
     *
     * @param  array<string, mixed>  $input
     * @param  array<string, mixed>  $executionContext
     * @param  string|null  $rootRunId  first run of a retry chain (null = this run)
     * @param  array<string, array{status: string, outputs: array<string, mixed>|null, active_ports: list<string>|null}>  $seededNodes  nodes a retry starts already settled
     */
    public function start(
        GraphDefinition $graph,
        array $input,
        ?FlowExecutionOptions $options,
        string $definitionName,
        array $executionContext = [],
        ?DefinitionPin $pin = null,
        ?string $rootRunId = null,
        array $seededNodes = [],
    ): string {
        $options ??= new FlowExecutionOptions;
        $runId = $this->generateId();
        $startedAt = ($this->clock)();
        $sequenceOf = array_flip($graph->topologicalOrder());

        $this->storeTransaction(function () use ($graph, $runId, $definitionName, $input, $options, $startedAt, $sequenceOf, $executionContext, $pin, $rootRunId, $seededNodes): void {
            $attributes = [
                'id' => $runId,
                'definition_name' => $definitionName,
                'correlation_id' => $options->correlationId,
                'subject' => $options->subject,
                'idempotency_key' => $options->idempotencyKey,
                'dry_run' => false,
                'engine' => 'graph',
                'input' => $input,
                // Store the canonical graph (unredacted structure) so the queued
                // fan-out join can reload a suspended parent run's graph by id and
                // re-advance it. Same rationale as flow_definitions.graph.
                'graph' => (new GraphSerializer)->toArray($graph),
                'nodes_total' => count($graph->nodeIds()),
                'started_at' => $startedAt,
                'status' => RunState::Running->value,
                'metadata' => $options->metadata === [] ? null : $options->metadata,
                'limits' => $options->limits(),
                'queue' => $options->queue,
                'root_run_id' => $rootRunId ?? $runId,
                'execution_context' => $executionContext === [] ? null : $executionContext,
            ];

            if ($options->replayedFromRunId !== null) {
                $attributes['replayed_from_run_id'] = $options->replayedFromRunId;
            }

            if ($pin !== null) {
                $attributes['definition_version'] = $pin->version;
                $attributes['definition_checksum'] = $pin->checksum;
            }

            $this->store->runs()->create($attributes);

            foreach ($graph->nodeIds() as $id) {
                $node = $graph->node($id);

                if ($node === null) {
                    continue;
                }

                $seed = $seededNodes[$id] ?? null;

                $this->store->runNodes()->createOrUpdate($runId, $id, [
                    'node_type' => $node->type,
                    'sequence' => $sequenceOf[$id] ?? null,
                    'status' => $seed['status'] ?? NodeState::Pending->value,
                    'dry_run_skipped' => false,
                    // A retry starts these nodes settled, copied from the
                    // source run: never executed again.
                    ...($seed !== null ? [
                        'outputs' => $seed['outputs'],
                        'finished_at' => $startedAt,
                        ...($seed['active_ports'] !== null ? ['active_ports' => $seed['active_ports']] : []),
                    ] : []),
                ]);
            }
        });

        $this->events?->runStarted($runId, $definitionName, $pin?->version, $options->metadata, false);

        return $runId;
    }

    /**
     * Advance the run one pass. Serialized by a `flow_runs` row lock; ready
     * nodes are claimed by compare-and-set. Returns the node ids this pass
     * exclusively claimed and whether EVERY node is terminal. The run is
     * finalized when all nodes are terminal OR when it has settled with no work
     * in flight (nothing claimed, nothing running) — the latter covers a run
     * that stalls on a paused node, which finalizes as `paused` (not terminal).
     */
    public function advance(string $runId, GraphDefinition $graph): CoordinatorDecision
    {
        /** @var list<string> $claimed */
        $claimed = [];
        $allTerminal = false;
        $settled = false;
        $finalized = false;
        $compensationClaimed = false;
        /** @var list<array{nodeId: string, nodeType: string, sequence: int, state: NodeState}> $settledTransitions */
        $settledTransitions = [];
        $sequenceOf = array_flip($graph->topologicalOrder());

        $maxFanOut = null;
        $rootRunId = null;

        $this->storeTransaction(function () use ($runId, $graph, $sequenceOf, &$claimed, &$allTerminal, &$settled, &$finalized, &$compensationClaimed, &$settledTransitions, &$maxFanOut, &$rootRunId): void {
            // Serialize advancement: two coordinators for the same run cannot
            // interleave readiness resolution + claiming. The lock is taken
            // through the store so it lands on the store connection (and on
            // the host table when the store is not Eloquent `flow_runs`).
            $runRow = $this->lockRun($runId);

            // Limits come from the run row (written at start), never from
            // options held in memory: every coordinator pass sees the same budget.
            ['max_steps' => $maxSteps, 'max_fan_out' => $maxFanOut] = $this->limitsOf($runRow);
            $rootRunId = is_object($runRow) && isset($runRow->root_run_id) && is_string($runRow->root_run_id) ? $runRow->root_run_id : null;

            /** @var array<string, NodeState> $states */
            $states = [];

            // Poison spreads one level per readiness pass, and blocking claims no
            // jobs to re-trigger the coordinator, so drain all newly-blocked
            // nodes here before reading readiness/allTerminal — otherwise a run
            // whose last work is blocked would never finalize.
            while (true) {
                $states = $this->store->runNodes()->states($runId);
                $decision = $this->readiness->resolve($graph, $states, $this->activePortsFor($runId));

                if ($decision->blocked !== [] || $decision->skipped !== []) {
                    foreach ($decision->blocked as $id) {
                        $node = $graph->node($id);

                        if ($node === null) {
                            continue;
                        }

                        $this->store->runNodes()->createOrUpdate($runId, $id, [
                            'node_type' => $node->type,
                            'sequence' => $sequenceOf[$id] ?? null,
                            'status' => NodeState::Blocked->value,
                            'dry_run_skipped' => false,
                            'finished_at' => ($this->clock)(),
                        ]);

                        // Collected here, broadcast AFTER the transaction commits
                        // (see advance()) — never synchronously while holding the
                        // row lock.
                        $settledTransitions[] = [
                            'nodeId' => $id,
                            'nodeType' => $node->type,
                            'sequence' => $sequenceOf[$id] ?? 0,
                            'state' => NodeState::Blocked,
                        ];
                    }

                    // A branch not taken: every incoming wire is dead, so the
                    // node is skipped without running. The empty active_ports
                    // list is what lets the NEXT pass of this loop see all of
                    // its own wires as dead and skip what depended only on it.
                    foreach ($decision->skipped as $id) {
                        $node = $graph->node($id);

                        if ($node === null) {
                            continue;
                        }

                        $this->store->runNodes()->createOrUpdate($runId, $id, [
                            'node_type' => $node->type,
                            'sequence' => $sequenceOf[$id] ?? null,
                            'status' => NodeState::Skipped->value,
                            'dry_run_skipped' => false,
                            'active_ports' => [],
                            'finished_at' => ($this->clock)(),
                        ]);

                        $settledTransitions[] = [
                            'nodeId' => $id,
                            'nodeType' => $node->type,
                            'sequence' => $sequenceOf[$id] ?? 0,
                            'state' => NodeState::Skipped,
                        ];
                    }

                    continue;
                }

                $executed = 0;
                foreach ($states as $state) {
                    if (! in_array($state, [NodeState::Pending, NodeState::Blocked, NodeState::Skipped], true)) {
                        $executed++;
                    }
                }

                $refused = false;

                foreach ($decision->ready as $id) {
                    if ($maxSteps !== null && $executed >= $maxSteps) {
                        // Step budget spent: refuse the node (failed, never
                        // claimed) and loop so poison blocks its dependants.
                        $this->refuseForLimit($runId, $graph, $id, $sequenceOf[$id] ?? null, $maxSteps);
                        $refused = true;

                        continue;
                    }

                    if ($this->store->runNodes()->claim($runId, $id, ($this->clock)())) {
                        $claimed[] = $id;
                        $states[$id] = NodeState::Running;
                        $executed++;
                    }
                }

                if ($refused && $claimed === []) {
                    continue;
                }

                $allTerminal = $decision->allTerminal;

                break;
            }

            // A run with no work in flight (nothing newly claimed, nothing still
            // running) and no ready/blocked work left cannot advance on its own —
            // it has stalled (e.g. it settled on a paused node). Finalize it here
            // so it does not hang as `running` forever waiting for a job that will
            // never be dispatched.
            $running = 0;
            foreach ($states as $state) {
                if ($state === NodeState::Running) {
                    $running++;
                }
            }
            $settled = $claimed === [] && $running === 0;

            // Finalize INSIDE the row lock so duplicate coordinators cannot race
            // to overwrite finished_at/duration_ms/output; finalizeRun() is also
            // idempotent (it no-ops once the run has left `running`).
            if ($allTerminal || $settled) {
                $finalized = $this->finalizeRun($runId, $graph);
            }

            // CLAIM compensation under the SAME row lock (claim-before-execute,
            // like the node claim), checked on the finalizing pass AND on every
            // allTerminal retry. Finalize + claim commit ATOMICALLY, so no run
            // is ever finalized without its claim; a retry claims (and then
            // compensates) only while compensation_status is still NULL — e.g.
            // a run finalized before this feature shipped. Once claimed, user
            // compensators are NEVER re-run: a worker that dies after the
            // commit but before the rollback leaves the claim's provisional
            // 'failed' in place as the observable outcome (by design —
            // re-running user compensators on a retry would double-compensate).
            // The row lock serializes duplicate coordinators, so exactly one
            // pass ever claims.
            if ($finalized || $allTerminal) {
                $compensationClaimed = $this->claimCompensation($runId, $graph);
            }
        });

        // Broadcasting runs OUTSIDE the row lock (a slow/failing driver must
        // never stall duplicate coordinators/joins on the flow_runs lock) and
        // AFTER the transaction has committed, so a subscriber never observes a
        // transition before its persisted state is durable.
        if ($this->progressBroadcaster !== null) {
            foreach ($settledTransitions as $transition) {
                $this->progressBroadcaster->nodeTransitioned($runId, $transition['nodeId'], $transition['nodeType'], $transition['state'], $transition['sequence']);
            }

            if ($finalized) {
                $this->broadcastRunProgress($runId, $graph);
            }
        }

        // Emitted once: only the pass that finalized the run (under the row
        // lock, idempotent) announces it, after the commit.
        if ($finalized) {
            $this->emitRunFinished($runId, $graph);
        }

        // Graph saga runs OUTSIDE the row lock (compensators are user code that
        // must never hold a `flow_runs` lock), only on the pass that CLAIMED
        // compensation above. Running it BEFORE resumeParentIfChild makes a
        // compensated child report `compensated` to the join ledger in the
        // common case — but this ordering is BEST-EFFORT: under at-least-once
        // delivery a duplicate coordinator can drive the join with the
        // pre-compensation `failed` status while this pass is still
        // compensating. That is acceptable: both are truthful terminal states
        // for the join (the ledger's status is audit detail; the child run row
        // itself still ends `compensated`), and the join fires exactly once
        // either way.
        if ($compensationClaimed) {
            // A subscriber that already saw the pre-compensation snapshot
            // (broadcast above, before this saga even ran) must also see the
            // run settle as `compensated` on a full rollback — re-broadcast
            // AFTER persisting the outcome (compensateIfFailed's own writes),
            // never before it. broadcastRunProgress() re-reads the run's
            // now-current status fresh from the store, so it reports the real
            // post-compensation state.
            if ($this->compensateIfFailed($runId, $graph) && $this->progressBroadcaster !== null) {
                $this->broadcastRunProgress($runId, $graph);
            }
        }

        // Drive the parent join AFTER the lock is released (so the child's
        // terminal state is committed first) whenever the run is terminal — not
        // only on the finalizing pass. This makes the join re-drivable: if a join
        // block-wait timed out and the coordinator job was retried, the retry
        // (finalized=false, allTerminal=true) re-attempts it. resumeParentIfChild
        // self-gates (not a child / not terminal / already joined) and its
        // completeChild CAS keeps it idempotent.
        if ($finalized || $allTerminal) {
            $this->resumeParentIfChild($runId);
        }

        return new CoordinatorDecision($claimed, $allTerminal, $maxFanOut, $rootRunId);
    }

    /**
     * The output ports each settled node activated (branching nodes only). A
     * repository that does not implement {@see BranchAwareRunNodeRepository}
     * is read through its plain node rows instead — same data, one heavier
     * query.
     *
     * @return array<string, list<string>>
     */
    private function activePortsFor(string $runId): array
    {
        $runNodes = $this->store->runNodes();

        if ($runNodes instanceof BranchAwareRunNodeRepository) {
            return $runNodes->activePorts($runId);
        }

        $ports = [];

        foreach ($runNodes->forRun($runId) as $row) {
            if (is_array($row->active_ports ?? null)) {
                $ports[(string) $row->node_id] = array_values(array_map('strval', $row->active_ports));
            }
        }

        return $ports;
    }

    /**
     * If the just-finalized run is a spawned child, record its completion in the
     * join ledger; when it is the last child, the join flips the suspended parent
     * node and we re-advance the parent run (reloading its graph from
     * `flow_runs.graph`).
     */
    private function resumeParentIfChild(string $runId): void
    {
        if ($this->join === null || $this->bus === null) {
            return; // no queued-join wiring bound (e.g. a bare coordinator)
        }

        $child = $this->store->runs()->find($runId);

        if ($child === null) {
            return;
        }

        // Only a TERMINAL child drives the join. A child that merely paused (e.g.
        // on a nested queued control node) is not done — recording it would flip
        // the ledger row off `running` and let the outer parent resume before the
        // nested children finish. When the child later reaches a terminal state
        // its finalize re-enters here and drives the join for real.
        $childState = RunState::tryFrom((string) $child->status);

        if ($childState === null || ! $childState->isTerminal()) {
            return;
        }

        $joinResult = $this->join->childCompleted(
            $runId,
            (string) $child->status,
            is_array($child->output) ? $child->output : null,
        );

        if ($joinResult === null) {
            return; // not a child, a duplicate, or not the last sibling
        }

        $parent = $this->store->runs()->find($joinResult->parentRunId);

        if ($parent === null || ! is_array($parent->graph)) {
            return;
        }

        // Bounds the crash-window recovery in JoinCoordinator::childCompleted():
        // once the parent run has genuinely finished through some other path,
        // stop re-dispatching for every future duplicate delivery of this same
        // child completion — a $joinResult reconstructed from an already-
        // terminal parent NODE stays available forever, but there is nothing
        // left to advance once the parent RUN itself is terminal.
        $parentRunState = RunState::tryFrom((string) $parent->status);

        if ($parentRunState !== null && $parentRunState->isTerminal()) {
            return;
        }

        $parentGraph = (new GraphSerializer)->fromArray($parent->graph);
        $this->seedMissingPendingRows($joinResult->parentRunId, $parentGraph);

        $this->bus->dispatch(new CoordinatorJob(
            runId: $joinResult->parentRunId,
            graph: $parentGraph,
            definitionName: (string) $parent->definition_name,
            input: is_array($parent->input) ? $parent->input : [],
            queue: $parent->queue ?? $this->queue,
            lockStore: $this->lockStore,
            lockSeconds: $this->lockSeconds,
            lockRetrySeconds: $this->lockRetrySeconds,
            executionContext: is_array($parent->execution_context) ? $parent->execution_context : [],
            metadata: is_array($parent->metadata) ? $parent->metadata : [],
        ));
    }

    private function seedMissingPendingRows(string $runId, GraphDefinition $graph): void
    {
        $existing = [];

        foreach ($this->store->runNodes()->forRun($runId) as $row) {
            $existing[(string) $row->node_id] = true;
        }

        $sequenceOf = array_flip($graph->topologicalOrder());

        foreach ($graph->nodes as $node) {
            if (isset($existing[$node->id])) {
                continue;
            }

            $this->store->runNodes()->createOrUpdate($runId, $node->id, [
                'node_type' => $node->type,
                'sequence' => $sequenceOf[$node->id] ?? 0,
                'status' => NodeState::Pending->value,
                'dry_run_skipped' => false,
            ]);
        }
    }

    /**
     * Release a claim the coordinator won but could not enqueue a node job for,
     * so a retry re-claims and re-dispatches it (used by {@see CoordinatorJob}
     * when the queue backend throws mid-wave).
     */
    public function releaseClaim(string $runId, string $nodeId): bool
    {
        return $this->store->runNodes()->releaseClaim($runId, $nodeId);
    }

    /**
     * Roll up and persist the run's terminal fields. Finalizes a run in a
     * non-terminal state — `running` OR `paused` (a suspended fan-out/sub-flow
     * parent being resumed by the join). Returns true iff THIS call actually
     * finalized it; false on the idempotent no-op (already terminal) so a
     * duplicate coordinator does not re-drive the parent join.
     */
    private function emitRunFinished(string $runId, GraphDefinition $graph): void
    {
        if ($this->events === null) {
            return;
        }

        $run = $this->store->runs()->find($runId);
        $state = $run !== null ? RunState::tryFrom((string) $run->status) : null;

        if ($run === null || $state === null) {
            return;
        }

        /** @var array<string, array{state: NodeState, error: string|null}> $rows */
        $rows = [];

        foreach ($this->store->runNodes()->forRun($runId) as $row) {
            $rows[(string) $row->node_id] = [
                'state' => NodeState::from((string) $row->status),
                'error' => is_string($row->error_message) ? $row->error_message : null,
            ];
        }

        $failedNodeId = null;

        foreach ($graph->topologicalOrder() as $id) {
            $node = $rows[$id] ?? null;

            if ($node !== null && $node['state'] !== NodeState::Blocked && $node['state']->isFailure()) {
                $failedNodeId = $id;

                break;
            }
        }

        $this->events->runFinished(
            $runId,
            (string) $run->definition_name,
            $run->definition_version,
            is_array($run->metadata) ? $run->metadata : [],
            false,
            $state,
            $failedNodeId,
            $failedNodeId !== null ? $rows[$failedNodeId]['error'] : null,
        );
    }

    /**
     * @return array{max_steps: int|null, max_fan_out: int|null}
     */
    private function limitsOf(?object $runRow): array
    {
        $raw = $runRow->limits ?? null;
        $limits = is_string($raw) ? json_decode($raw, true) : (is_array($raw) ? $raw : null);
        $limits = is_array($limits) ? $limits : [];
        $positive = static fn (mixed $value): ?int => is_int($value) && $value >= 1 ? $value : null;

        return [
            'max_steps' => $positive($limits['max_steps'] ?? null),
            'max_fan_out' => $positive($limits['max_fan_out'] ?? null),
        ];
    }

    private function refuseForLimit(string $runId, GraphDefinition $graph, string $nodeId, ?int $sequence, int $maxSteps): void
    {
        $node = $graph->node($nodeId);
        $limit = new FlowLimitExceededException(FlowLimitExceededException::MAX_STEPS, $maxSteps);
        $now = ($this->clock)();

        $this->store->runNodes()->createOrUpdate($runId, $nodeId, [
            'node_type' => $node->type ?? '',
            'sequence' => $sequence,
            'status' => NodeState::Failed->value,
            'dry_run_skipped' => false,
            'error_class' => $limit::class,
            'error_message' => $limit->getMessage(),
            'started_at' => $now,
            'finished_at' => $now,
        ]);
    }

    private function finalizeRun(string $runId, GraphDefinition $graph): bool
    {
        $run = $this->store->runs()->find($runId);

        // Idempotent: finalize only a run still in a non-terminal state (`running`
        // or `paused` — the latter is a suspended fan-out/sub-flow parent being
        // resumed by the join). Once it reached a terminal RunState a duplicate
        // coordinator must not overwrite its terminal fields.
        $current = $run !== null ? RunState::tryFrom((string) $run->status) : null;

        if ($current === null || $current->isTerminal()) {
            return false;
        }

        $nodes = $this->store->runNodes()->forRun($runId);

        /** @var array<string, NodeState> $states */
        $states = [];
        /** @var array<string, mixed> $output */
        $output = [];

        $limitHit = false;

        foreach ($nodes as $row) {
            $states[(string) $row->node_id] = NodeState::from((string) $row->status);
            $limitHit = $limitHit || $row->error_class === FlowLimitExceededException::class;

            if ($row->status === NodeState::Succeeded->value && is_array($row->outputs)) {
                $output[(string) $row->node_id] = $row->outputs;
            }
        }

        $runState = RunRollup::withLimitHit(RunRollup::state($graph, $states), $limitHit);
        $counters = RunRollup::counters($states);

        // The aggregate snapshot broadcasts AFTER this transaction commits (see
        // advance()) — never synchronously while holding the flow_runs row
        // lock, or a slow/failing broadcast driver could stall duplicate
        // coordinators/joins on a lock that has nothing to do with broadcasting.
        $attributes = [
            'status' => $runState->value,
            'output' => $output,
            'nodes_completed' => $counters['completed'],
            'nodes_failed' => $counters['failed'],
        ];

        // A paused run is not finished: keep finished_at / duration_ms null so
        // it is not treated as completed (matching v1's paused-run invariant).
        if ($runState !== RunState::Paused) {
            $finishedAt = ($this->clock)();
            $attributes['finished_at'] = $finishedAt;
            $attributes['duration_ms'] = $this->durationMs($run->started_at, $finishedAt);
        }

        $this->store->runs()->update($runId, $attributes);

        return true;
    }

    /**
     * Broadcast the aggregate progress snapshot from the JUST-COMMITTED run
     * row (read fresh, after {@see finalizeRun()}'s transaction released the
     * lock) rather than recomputing — reuses the DB's own committed truth
     * instead of re-deriving state outside the lock that produced it.
     */
    private function broadcastRunProgress(string $runId, GraphDefinition $graph): void
    {
        if ($this->progressBroadcaster === null) {
            return;
        }

        $run = $this->store->runs()->find($runId);

        if ($run === null) {
            return;
        }

        $runState = RunState::tryFrom((string) $run->status);

        if ($runState === null) {
            return;
        }

        $this->progressBroadcaster->runProgressUpdated(
            $runId,
            $runState,
            count($graph->nodeIds()),
            (int) $run->nodes_completed,
            (int) $run->nodes_failed,
        );
    }

    /**
     * CLAIM compensation for a run in a failure state. MUST be called under the
     * `flow_runs` row lock: the lock serializes duplicate coordinators, so the
     * read-then-write below is race-free and exactly one pass ever claims. The
     * claim is recorded as a provisional `compensation_status = 'failed'` —
     * truthful if this worker dies mid-rollback (compensation did not complete)
     * and flipped to `'succeeded'` by {@see compensateIfFailed()} on a full
     * rollback. The claim is CONSERVATIVE: a run whose succeeded regular nodes
     * turn out not to be compensatable is claimed and then CLEARED by
     * {@see compensateIfFailed()} when the saga attempts nothing, so it still
     * ends with `compensation_status` null; only a run with no structural
     * compensation work at all (no aggregate, no legacy compensator, no
     * succeeded regular node) skips the claim outright.
     */
    private function claimCompensation(string $runId, GraphDefinition $graph): bool
    {
        if ($this->saga === null) {
            return false;
        }

        $run = $this->store->runs()->find($runId);

        if ($run === null) {
            return false;
        }

        $state = RunState::tryFrom((string) $run->status);

        if (! in_array($state, [RunState::Failed, RunState::PartiallySucceeded], true)) {
            return false;
        }

        // Already claimed (by this pass on an earlier retry, or by a concurrent
        // coordinator that held the lock first): never re-run user compensators.
        if ($run->compensation_status !== null) {
            return false;
        }

        // hasCompensationWork() is purely structural (no container resolution,
        // no user code), so scanning under the lock is safe. It is deliberately
        // CONSERVATIVE for regular succeeded nodes — compensateIfFailed() clears
        // the provisional claim when the pass finds nothing to attempt, so a
        // no-compensator run still ends with compensation_status null.
        if (! $this->saga->hasCompensationWork($graph, $this->store->runNodes()->states($runId))) {
            return false;
        }

        $this->store->runs()->update($runId, ['compensation_status' => 'failed']);

        return true;
    }

    /**
     * Run the graph saga for a run whose compensation THIS pass claimed via
     * {@see claimCompensation()}. Reads node states/outputs back from
     * persistence (the queued path's only shared channel — under enabled
     * redaction, compensators therefore see the REDACTED outputs, same caveat
     * as inter-node routing). The run is marked `compensated` only on a FULL
     * rollback; a partial one keeps the provisional
     * `compensation_status = 'failed'` and the failure status.
     *
     * @return bool true when this pass ran a saga that fully succeeded and
     *              flipped the run to `RunState::Compensated` — the caller
     *              uses this to decide whether a follow-up broadcast is
     *              needed (a run whose compensation was never attempted, or
     *              failed/partial, already has an accurate broadcast from
     *              before this method ran).
     */
    private function compensateIfFailed(string $runId, GraphDefinition $graph): bool
    {
        if ($this->saga === null) {
            return false;
        }

        $run = $this->store->runs()->find($runId);

        if ($run === null) {
            return false;
        }

        $state = RunState::tryFrom((string) $run->status);

        if (! in_array($state, [RunState::Failed, RunState::PartiallySucceeded], true)) {
            return false;
        }

        /** @var array<string, NodeState> $states */
        $states = [];
        /** @var array<string, array<string, mixed>> $outputs */
        $outputs = [];

        foreach ($this->store->runNodes()->forRun($runId) as $row) {
            $states[(string) $row->node_id] = NodeState::from((string) $row->status);

            if ($row->status === NodeState::Succeeded->value && is_array($row->outputs)) {
                $outputs[(string) $row->node_id] = $row->outputs;
            }
        }

        $report = $this->saga->compensate(
            $runId,
            (string) $run->definition_name,
            $graph,
            $states,
            $outputs,
            $this->compensationStrategy,
            is_array($run->input) ? $run->input : [],
            queued: true,
        );

        if (! $report->attempted()) {
            // Load-bearing, not just defensive: the structural claim is
            // conservative (it cannot know whether a regular node's handler is
            // compensatable without resolving user code), so a claimed run with
            // nothing to actually roll back lands here — clear the provisional
            // claim so its compensation_status ends null, same as the sync path.
            $this->store->runs()->update($runId, ['compensation_status' => null]);

            return false;
        }

        $attributes = [
            'compensated' => $report->fullySucceeded(),
            'compensation_status' => $report->fullySucceeded() ? 'succeeded' : 'failed',
        ];

        if ($report->fullySucceeded()) {
            $attributes['status'] = RunState::Compensated->value;
        }

        $this->store->runs()->update($runId, $attributes);

        return $report->fullySucceeded();
    }

    private function durationMs(mixed $startedAt, DateTimeImmutable $finishedAt): ?int
    {
        if (! $startedAt instanceof \DateTimeInterface) {
            return null;
        }

        return (int) round(((float) $finishedAt->format('U.u') - (float) $startedAt->format('U.u')) * 1000);
    }

    private function connection(): ConnectionInterface
    {
        $name = $this->store instanceof LockableFlowStore
            ? $this->store->connectionName()
            : $this->connectionName;

        return $this->connections->connection($name);
    }

    /**
     * @param  callable(): mixed  $callback
     */
    private function storeTransaction(callable $callback): mixed
    {
        return $this->store->transaction($callback);
    }

    private function lockRun(string $runId): ?object
    {
        if ($this->store instanceof LockableFlowStore) {
            return $this->store->lockRunForUpdate($runId);
        }

        return $this->connection()->table('flow_runs')->where('id', $runId)->lockForUpdate()->first();
    }

    private function generateId(): string
    {
        $data = random_bytes(16);
        $data[6] = chr((ord($data[6]) & 0x0F) | 0x40);
        $data[8] = chr((ord($data[8]) & 0x3F) | 0x80);

        return vsprintf('%s%s-%s-%s-%s-%s%s%s', str_split(bin2hex($data), 4));
    }
}
