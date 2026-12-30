<?php

declare(strict_types=1);

namespace Padosoft\LaravelFlow\Executor;

use Closure;
use DateTimeImmutable;
use Padosoft\LaravelFlow\Broadcasting\GraphProgressBroadcaster;
use Padosoft\LaravelFlow\Contracts\FlowStore;
use Padosoft\LaravelFlow\Embedded\EmbeddedMode;
use Padosoft\LaravelFlow\Exceptions\FlowLimitExceededException;
use Padosoft\LaravelFlow\Executor\State\NodeState;
use Padosoft\LaravelFlow\Executor\State\RunState;
use Padosoft\LaravelFlow\FlowExecutionOptions;
use Padosoft\LaravelFlow\Graph\GraphDefinition;
use Padosoft\LaravelFlow\Graph\GraphSerializer;
use Padosoft\LaravelFlow\IssuedApprovalToken;
use Padosoft\LaravelFlow\Node\NodeRegistry;
use Padosoft\LaravelFlow\Node\ProducesRunResponse;

/**
 * Synchronous graph executor: the correctness reference for the queued
 * coordinator (C-PR5). It drives a {@see ReadinessResolver} loop, running each
 * ready node through the shared {@see NodeExecutor}, marking poisoned-upstream
 * nodes `blocked`, and rolling the per-node states up into a {@see RunState}.
 * A dry run passes a null store so it writes zero rows.
 *
 * @api
 */
final class GraphRunner
{
    /**
     * @param  Closure(): DateTimeImmutable  $clock
     */
    public function __construct(
        private readonly NodeExecutor $executor,
        private readonly ReadinessResolver $readiness,
        private readonly Closure $clock,
        private readonly ?FlowStore $store = null,
        private readonly ?GraphSaga $saga = null,
        private readonly string $compensationStrategy = GraphSaga::STRATEGY_REVERSE_ORDER,
        private readonly ?GraphProgressBroadcaster $progressBroadcaster = null,
        private readonly ?GraphEvents $events = null,
        private readonly ?NodeRegistry $registry = null,
    ) {}

    /**
     * @param  array<string, mixed>  $input
     * @param  array<string, mixed>  $executionContext  host context captured at start (see ExecutionContextResolver)
     */
    public function run(
        GraphDefinition $graph,
        array $input,
        ?FlowExecutionOptions $options = null,
        bool $dryRun = false,
        string $definitionName = 'graph',
        array $executionContext = [],
        ?DefinitionPin $pin = null,
        ?string $rootRunId = null,
    ): GraphRunResult {
        $options ??= new FlowExecutionOptions;
        $store = $dryRun ? null : $this->store;
        $runId = $this->generateId();
        $startedAt = ($this->clock)();

        $sequenceOf = array_flip($graph->topologicalOrder());
        $nodesTotal = count($graph->nodeIds());

        // Root nodes (no incoming wire) receive the run input on the conventional
        // `input` port — this is how the compiled v1 first step reads the flow
        // input, and it is a harmless no-op for graph nodes without an `input`
        // port (the router only reads config for ports the node actually has).
        $hasIncoming = NodeRouting::nodesWithIncoming($graph);

        $this->persistRunStarted($store, $graph, $runId, $definitionName, $input, $dryRun, $nodesTotal, $startedAt, $options, $executionContext, $pin, $rootRunId);
        $scope = new RunScope($input, $executionContext, $options->metadata, $rootRunId ?? $runId, $options->maxFanOut);
        $executedNodes = 0;
        $limitHit = false;
        /** @var array<string, string|null> $eventErrors redacted per-node error messages */
        $eventErrors = [];
        $this->events?->runStarted($runId, $definitionName, $pin?->version, $options->metadata, $dryRun);

        /** @var array<string, NodeState> $states */
        $states = [];
        /** @var array<string, array<string, mixed>> $outputs */
        $outputs = [];
        /** @var array<string, string> $errors */
        $errors = [];
        /** @var array<string, IssuedApprovalToken> $approvalTokens */
        $approvalTokens = [];
        /** @var array<string, list<string>> $activePorts output ports activated by branching nodes (see NodeResult::branch()) */
        $activePorts = [];

        while (true) {
            $decision = $this->readiness->resolve($graph, $states, $activePorts);

            if ($decision->allTerminal) {
                break;
            }

            $progressed = false;

            foreach ($decision->blocked as $id) {
                $states[$id] = NodeState::Blocked;
                $this->persistBlocked($store, $runId, $graph, $id, $sequenceOf[$id] ?? null, $dryRun);
                $progressed = true;
            }

            // A node whose every incoming wire is dead (a branch not taken) is
            // skipped without running; its own ports are all dead in turn, so
            // the next resolve() pass skips everything that depended only on it.
            foreach ($decision->skipped as $id) {
                $states[$id] = NodeState::Skipped;
                $activePorts[$id] = [];
                $this->persistSkipped($store, $runId, $graph, $id, $sequenceOf[$id] ?? null, $dryRun);
                $progressed = true;
            }

            foreach ($decision->ready as $id) {
                $node = $graph->node($id);

                if ($node === null) {
                    continue;
                }

                if ($options->maxSteps !== null && $executedNodes >= $options->maxSteps) {
                    // The run reached its step budget: this node is refused
                    // (failed, never executed) and poison blocks what depends on it.
                    $limit = new FlowLimitExceededException(FlowLimitExceededException::MAX_STEPS, $options->maxSteps);
                    $states[$id] = NodeState::Failed;
                    $errors[$id] = $limit->getMessage();
                    $eventErrors[$id] = $limit->getMessage();
                    $limitHit = true;
                    $this->persistLimitRefused($store, $runId, $node->type, $id, $sequenceOf[$id] ?? null, $limit);
                    $progressed = true;

                    continue;
                }

                $executedNodes++;
                $node = NodeRouting::seedRootInput($node, ! isset($hasIncoming[$id]), $input);

                $execution = $this->executor->execute(
                    $runId,
                    $definitionName,
                    $node,
                    NodeRouting::connectionsInto($graph, $id, $sequenceOf),
                    $outputs,
                    $dryRun,
                    $sequenceOf[$id] ?? 0,
                    $store,
                    false,
                    $scope,
                );

                $states[$id] = $execution->state;

                if ($execution->state === NodeState::Succeeded) {
                    $outputs[$id] = $execution->outputs;

                    if ($execution->activePorts !== null) {
                        $activePorts[$id] = $execution->activePorts;
                    }
                }

                if ($execution->error !== null) {
                    $errors[$id] = $execution->error->getMessage();
                    $eventErrors[$id] = $execution->errorMessage;
                }

                if ($execution->issuedApprovalToken !== null) {
                    $approvalTokens[$id] = $execution->issuedApprovalToken;
                }

                $progressed = true;
            }

            if (! $progressed) {
                break; // safety net: no ready node and nothing new blocked
            }
        }

        $runState = RunRollup::withLimitHit(RunRollup::state($graph, $states), $limitHit);

        // Persist the terminal state BEFORE compensation — v1's order, and the
        // same order as the queued coordinator's finalizeRun: finished_at /
        // duration_ms measure EXECUTION only (not rollback time), and a fatal
        // inside a user compensator can no longer strand the run row `running`.
        $this->persistRunFinished($store, $runId, $runState, $states, $outputs, $startedAt);

        if ($this->events !== null) {
            $failedNodeId = null;

            foreach ($graph->topologicalOrder() as $id) {
                $state = $states[$id] ?? null;

                if ($state !== null && $state !== NodeState::Blocked && $state->isFailure()) {
                    $failedNodeId = $id;

                    break;
                }
            }

            $this->events->runFinished($runId, $definitionName, $pin?->version, $options->metadata, $dryRun, $runState, $failedNodeId, $failedNodeId !== null ? ($eventErrors[$failedNodeId] ?? null) : null);
        }

        // Aggregate progress snapshot broadcasts AFTER the persist above — same
        // "durable before observable" ordering as the queued coordinator (which
        // re-reads its just-committed row rather than broadcast mid-transaction).
        // Still decoupled from persistence.enabled: a subscriber-visible
        // settle-point is announced regardless of whether $store is null, only
        // ! $dryRun gates it (a dry run has zero externally-observable side
        // effects).
        $counters = RunRollup::counters($states);

        if (! $dryRun && $this->progressBroadcaster !== null) {
            $this->progressBroadcaster->runProgressUpdated($runId, $runState, $nodesTotal, $counters['completed'], $counters['failed']);
        }

        // Graph saga: a failed run rolls back its COMPLETED nodes (reverse-
        // topological order / opt-in parallel; aggregate compensator last).
        // Never on a dry run — compensation is a real side effect. The run is
        // marked `compensated` ONLY when every intended compensator succeeded;
        // the outcome is persisted as a follow-up update to the already-
        // terminal row (Failed/PartiallySucceeded -> Compensated is a legal
        // transition).
        if (! $dryRun && $this->saga !== null && in_array($runState, [RunState::Failed, RunState::PartiallySucceeded], true)) {
            $sagaReport = $this->saga->compensate($runId, $definitionName, $graph, $states, $outputs, $this->compensationStrategy, $input);

            if ($sagaReport->attempted()) {
                if ($sagaReport->fullySucceeded()) {
                    $runState = RunState::Compensated;
                }

                $this->persistCompensationOutcome($store, $runId, $sagaReport);

                // A subscriber that already saw the pre-compensation snapshot
                // (failed/partially_succeeded, broadcast above) must also see
                // the run settle as `compensated` on a full rollback — a
                // second, ACCURATE snapshot after persisting the outcome,
                // never before it (same durable-before-observable ordering).
                if ($this->progressBroadcaster !== null && $runState === RunState::Compensated) {
                    $this->progressBroadcaster->runProgressUpdated($runId, $runState, $nodesTotal, $counters['completed'], $counters['failed']);
                }
            }
        }

        $nodeTypes = [];

        foreach ($graph->topologicalOrder() as $id) {
            $node = $graph->node($id);

            if ($node !== null) {
                $nodeTypes[$id] = $node->type;
            }
        }

        return new GraphRunResult($runId, $runState, $states, $outputs, $errors, $approvalTokens, $nodeTypes, $this->runResponse($nodeTypes, $states, $outputs));
    }

    /**
     * The `response` output of the last (topological order) succeeded node
     * whose handler implements {@see ProducesRunResponse}; null when none.
     *
     * @param  array<string, string>  $nodeTypes
     * @param  array<string, NodeState>  $states
     * @param  array<string, array<string, mixed>>  $outputs
     * @return array<string, mixed>|null
     */
    private function runResponse(array $nodeTypes, array $states, array $outputs): ?array
    {
        if ($this->registry === null) {
            return null;
        }

        $response = null;

        foreach ($nodeTypes as $id => $type) {
            if (($states[$id] ?? null) !== NodeState::Succeeded || ! $this->registry->has($type)) {
                continue;
            }

            if (! is_subclass_of($this->registry->get($type)->handlerClass, ProducesRunResponse::class)) {
                continue;
            }

            $candidate = $outputs[$id]['response'] ?? null;

            if (is_array($candidate)) {
                /** @var array<string, mixed> $candidate */
                $response = $candidate;
            }
        }

        return $response;
    }

    /**
     * @param  array<string, mixed>  $input
     * @param  array<string, mixed>  $executionContext
     */
    private function persistRunStarted(
        ?FlowStore $store,
        GraphDefinition $graph,
        string $runId,
        string $definitionName,
        array $input,
        bool $dryRun,
        int $nodesTotal,
        DateTimeImmutable $startedAt,
        FlowExecutionOptions $options,
        array $executionContext,
        ?DefinitionPin $pin,
        ?string $rootRunId = null,
    ): void {
        if ($store === null) {
            return;
        }

        $attributes = [
            'definition_name' => $definitionName,
            'correlation_id' => $options->correlationId,
            'dry_run' => $dryRun,
            'engine' => 'graph',
            'id' => $runId,
            'idempotency_key' => $options->idempotencyKey,
            'input' => $input,
            'nodes_total' => $nodesTotal,
            'started_at' => $startedAt,
            'status' => RunState::Running->value,
            'subject' => $options->subject,
            'metadata' => $options->metadata === [] ? null : $options->metadata,
            'limits' => $options->limits(),
            'queue' => $options->queue,
            'root_run_id' => $rootRunId ?? $runId,
            'execution_context' => $executionContext === [] ? null : $executionContext,
        ];

        // Store the canonical graph (unredacted structure) on EVERY graph run,
        // not only queued ones: a synchronously-started run can still pause on
        // an approval gate, and resuming it later needs to reload the graph by
        // run id — same rationale as QueueGraphCoordinator::start()'s write of
        // this column (and flow_definitions.graph before it).
        if (! $dryRun) {
            $attributes['graph'] = (new GraphSerializer)->toArray($graph);
        }

        if ($options->replayedFromRunId !== null) {
            $attributes['replayed_from_run_id'] = $options->replayedFromRunId;
        }

        if ($pin !== null) {
            $attributes['definition_version'] = $pin->version;
            $attributes['definition_checksum'] = $pin->checksum;
        }

        if ($this->embedded()) {
            $store->transaction(static function () use ($store, $attributes): void {
                $store->runs()->create($attributes);
            });

            return;
        }

        $store->runs()->create($attributes);
    }

    private function persistLimitRefused(?FlowStore $store, string $runId, string $nodeType, string $nodeId, ?int $sequence, FlowLimitExceededException $limit): void
    {
        if ($store === null) {
            return;
        }

        $now = ($this->clock)();
        $store->runNodes()->createOrUpdate($runId, $nodeId, [
            'node_type' => $nodeType,
            'sequence' => $sequence,
            'status' => NodeState::Failed->value,
            'dry_run_skipped' => false,
            'error_class' => $limit::class,
            'error_message' => $limit->getMessage(),
            'started_at' => $now,
            'finished_at' => $now,
        ]);
    }

    private function persistBlocked(?FlowStore $store, string $runId, GraphDefinition $graph, string $nodeId, ?int $sequence, bool $dryRun): void
    {
        $node = $graph->node($nodeId);

        if ($node === null) {
            return;
        }

        // Persist FIRST, broadcast SECOND — same durable-before-observable
        // ordering as NodeExecutor::persist() and the queued coordinator: a
        // subscriber must never observe `blocked` before the durable
        // `flow_run_nodes` row exists.
        if ($store !== null) {
            $store->runNodes()->createOrUpdate($runId, $nodeId, [
                'node_type' => $node->type,
                'sequence' => $sequence,
                'status' => NodeState::Blocked->value,
                'dry_run_skipped' => false,
                'finished_at' => ($this->clock)(),
            ]);
        }

        // Blocked nodes never reach NodeExecutor::persist() (poison propagation
        // marks them directly, no handler attempt) — broadcast here too, or a
        // live monitor would see the aggregate snapshot count them as failed
        // with no per-node transition event to explain why. Still decoupled
        // from persistence.enabled (fires even when $store is null); gated on
        // ! $dryRun like every other broadcast — a dry run is a simulation
        // with zero externally-observable side effects.
        if (! $dryRun && $this->progressBroadcaster !== null) {
            $this->progressBroadcaster->nodeTransitioned($runId, $nodeId, $node->type, NodeState::Blocked, $sequence ?? 0);
        }
    }

    /**
     * Mark a branch-skipped node (every incoming wire dead) `skipped`. Its
     * empty `active_ports` list is what lets a resumed/queued coordinator
     * re-derive that all of its own wires are dead.
     */
    private function persistSkipped(?FlowStore $store, string $runId, GraphDefinition $graph, string $nodeId, ?int $sequence, bool $dryRun): void
    {
        $node = $graph->node($nodeId);

        if ($node === null) {
            return;
        }

        // Persist FIRST, broadcast SECOND — same durable-before-observable
        // ordering as persistBlocked().
        if ($store !== null) {
            $store->runNodes()->createOrUpdate($runId, $nodeId, [
                'node_type' => $node->type,
                'sequence' => $sequence,
                'status' => NodeState::Skipped->value,
                'dry_run_skipped' => false,
                'active_ports' => [],
                'finished_at' => ($this->clock)(),
            ]);
        }

        if (! $dryRun && $this->progressBroadcaster !== null) {
            $this->progressBroadcaster->nodeTransitioned($runId, $nodeId, $node->type, NodeState::Skipped, $sequence ?? 0);
        }
    }

    /**
     * Record the saga outcome on the already-terminal run row (v1 vocabulary):
     * `compensated` flips only on a FULL rollback (which also advances the
     * status to `compensated`); a partial one records
     * `compensation_status = 'failed'` while the run keeps its failure state.
     */
    private function persistCompensationOutcome(?FlowStore $store, string $runId, GraphSagaReport $sagaReport): void
    {
        if ($store === null) {
            return;
        }

        $attributes = [
            'compensated' => $sagaReport->fullySucceeded(),
            'compensation_status' => $sagaReport->fullySucceeded() ? 'succeeded' : 'failed',
        ];

        if ($sagaReport->fullySucceeded()) {
            $attributes['status'] = RunState::Compensated->value;
        }

        $store->runs()->update($runId, $attributes);
    }

    /**
     * @param  array<string, NodeState>  $states
     * @param  array<string, array<string, mixed>>  $outputs
     */
    private function persistRunFinished(
        ?FlowStore $store,
        string $runId,
        RunState $runState,
        array $states,
        array $outputs,
        DateTimeImmutable $startedAt,
    ): void {
        if ($store === null) {
            return;
        }

        $counters = RunRollup::counters($states);

        $attributes = [
            'status' => $runState->value,
            'output' => $outputs,
            'nodes_completed' => $counters['completed'],
            'nodes_failed' => $counters['failed'],
        ];

        // A paused run is not finished: keep finished_at / duration_ms null so
        // it is not treated as completed (matching v1's paused-run invariant).
        if ($runState !== RunState::Paused) {
            $finishedAt = ($this->clock)();
            $attributes['finished_at'] = $finishedAt;
            $attributes['duration_ms'] = (int) round(((float) $finishedAt->format('U.u') - (float) $startedAt->format('U.u')) * 1000);
        }

        $store->runs()->update($runId, $attributes);
    }

    private function embedded(): bool
    {
        try {
            return EmbeddedMode::isEmbedded();
        } catch (\Throwable) {
            return false;
        }
    }

    private function generateId(): string
    {
        $data = random_bytes(16);
        $data[6] = chr((ord($data[6]) & 0x0F) | 0x40);
        $data[8] = chr((ord($data[8]) & 0x3F) | 0x80);

        return vsprintf('%s%s-%s-%s-%s-%s%s%s', str_split(bin2hex($data), 4));
    }
}
