<?php

declare(strict_types=1);

namespace Padosoft\LaravelFlow\Executor;

use Closure;
use DateTimeImmutable;
use Padosoft\LaravelFlow\Contracts\DefinitionRepository;
use Padosoft\LaravelFlow\Contracts\FlowStore;
use Padosoft\LaravelFlow\Contracts\NodeChildRepository;
use Padosoft\LaravelFlow\Executor\State\RunState;
use Padosoft\LaravelFlow\FlowEngine;
use Padosoft\LaravelFlow\FlowExecutionOptions;
use Padosoft\LaravelFlow\Graph\GraphDefinition;
use Padosoft\LaravelFlow\Graph\GraphSerializer;
use RuntimeException;

/**
 * Shared child-run primitive for the fan-out / sub-flow control nodes: loads a
 * published child flow and runs each child inline (synchronous executor) or
 * spawns pending children as their own queued runs, recording a
 * {@see NodeChildRepository} ledger row in both paths so a sub-flow is visible
 * for audit/Dashboard.
 *
 * @internal
 */
final class ChildFlowRunner
{
    /**
     * @param  Closure(): DateTimeImmutable  $clock
     */
    public function __construct(
        private readonly DefinitionRepository $definitions,
        private readonly FlowEngine $engine,
        private readonly NodeChildRepository $children,
        private readonly FlowStore $store,
        private readonly Closure $clock,
    ) {}

    public function loadGraph(string $flow, ?int $version): GraphDefinition
    {
        $stored = $version !== null
            ? $this->definitions->find($flow, $version)
            : $this->definitions->latest($flow, 'published');

        if ($stored === null) {
            throw new RuntimeException("No published version of flow [{$flow}] is available to run as a child.");
        }

        return (new GraphSerializer)->fromArray($stored->graph);
    }

    /**
     * Record an item as a `pending` child (no run spawned yet).
     *
     * @param  array<string, mixed>  $input
     */
    public function recordPending(string $parentRunId, string $parentNodeId, int $childIndex, string $flow, ?int $version, array $input): void
    {
        $this->children->recordPending($parentRunId, $parentNodeId, $childIndex, $flow, $version, $input);
    }

    /**
     * Spawn the next still-`pending` child (windowing): claim its ledger row
     * (`pending` -> `running`) and create its run. Returns false when no pending
     * item remains. Mutual exclusion between the two call sites (the control
     * node's initial burst and the join's release) comes from the atomic
     * {@see NodeChildRepository::claimNextPending()} claim inside the spawn
     * transaction — NOT from any cache lock — so two spawners can never take the
     * same slot even without caller-side serialization.
     */
    public function spawnNext(string $parentRunId, string $parentNodeId, ?GraphDefinition $graph = null): bool
    {
        return $this->store->transaction(fn (): bool => $this->claimAndDispatch($parentRunId, $parentNodeId, $graph));
    }

    /**
     * Spawn the next pending child ONLY while fewer than `maxConcurrency` are
     * already `running` — used by the control node's initial burst so a retried
     * execution (which re-runs the burst) never pushes in-flight children past
     * the cap. The join's {@see self::spawnNext()} needs no cap: it releases one
     * child per completion (1-for-1 under the join lock), which keeps in-flight
     * at the cap.
     */
    public function spawnNextIfUnderCap(string $parentRunId, string $parentNodeId, int $maxConcurrency, ?GraphDefinition $graph = null): bool
    {
        return $this->store->transaction(function () use ($parentRunId, $parentNodeId, $maxConcurrency, $graph): bool {
            if ($this->children->countRunning($parentRunId, $parentNodeId) >= $maxConcurrency) {
                return false;
            }

            return $this->claimAndDispatch($parentRunId, $parentNodeId, $graph);
        });
    }

    /**
     * Claim the next pending row (`pending` -> `running`) BEFORE dispatching, so
     * two concurrent spawners can never dispatch the same slot; the child run +
     * ledger activation commit together (a dispatch failure rolls the claim back
     * to pending), and the child's after-commit coordinator cannot drive the join
     * before the ledger row is committed. MUST run inside a transaction.
     */
    private function claimAndDispatch(string $parentRunId, string $parentNodeId, ?GraphDefinition $graph): bool
    {
        $claimed = $this->children->claimNextPending($parentRunId, $parentNodeId, ($this->clock)());

        if ($claimed === null) {
            return false;
        }

        $graph ??= $this->loadGraph($claimed->child_flow, $claimed->child_version);
        $input = is_array($claimed->input) ? $claimed->input : [];

        [$options, $root] = $this->childLineage($parentRunId, $parentNodeId, $claimed->child_index);
        $childRunId = $this->engine->dispatchChildGraph($graph, $input, $options, $claimed->child_flow, $root);
        $this->children->attachChildRun($parentRunId, $parentNodeId, $claimed->child_index, $childRunId);

        return true;
    }

    /**
     * Run a child flow inline (synchronous path): record it pending, run it, and
     * complete its ledger row. Returns the child's per-node output map and
     * whether it fully succeeded.
     *
     * @param  array<string, mixed>  $input
     * @return array{output: array<string, mixed>, succeeded: bool}
     */
    public function runInline(string $parentRunId, string $parentNodeId, GraphDefinition $graph, string $flow, ?int $version, array $input, int $childIndex): array
    {
        $this->children->recordPending($parentRunId, $parentNodeId, $childIndex, $flow, $version, $input);
        $this->children->claimNextPending($parentRunId, $parentNodeId, ($this->clock)());

        [$options, $root] = $this->childLineage($parentRunId, $parentNodeId, $childIndex);
        $result = $this->engine->runChildGraph($graph, $input, $options, $flow, $root);
        $now = ($this->clock)();

        $this->children->attachChildRun($parentRunId, $parentNodeId, $childIndex, $result->runId);
        $this->children->completeChild($result->runId, $result->state->value, $result->nodeOutputs, $now);

        return [
            'output' => $result->nodeOutputs,
            'succeeded' => $result->state === RunState::Succeeded,
        ];
    }

    /**
     * Same as {@see self::runInline()}, but a paused child leaves the ledger
     * row `running` so a later resume of that child can complete the row.
     * Used only by `flow.repeat`; fan-out/sub-flow keep the historical path.
     *
     * @param  array<string, mixed>  $input
     * @return array{output: array<string, mixed>, succeeded: bool, paused: bool, status: string}
     */
    public function runInlineAllowPause(string $parentRunId, string $parentNodeId, GraphDefinition $graph, string $flow, ?int $version, array $input, int $childIndex): array
    {
        $this->children->recordPending($parentRunId, $parentNodeId, $childIndex, $flow, $version, $input);
        $this->children->claimNextPending($parentRunId, $parentNodeId, ($this->clock)());

        [$options, $root] = $this->childLineage($parentRunId, $parentNodeId, $childIndex);
        $result = $this->engine->runChildGraph($graph, $input, $options, $flow, $root);
        $now = ($this->clock)();

        $this->children->attachChildRun($parentRunId, $parentNodeId, $childIndex, $result->runId);

        if ($result->state === RunState::Paused) {
            return [
                'output' => $result->nodeOutputs,
                'succeeded' => false,
                'paused' => true,
                'status' => $result->state->value,
            ];
        }

        $this->children->completeChild($result->runId, $result->state->value, $result->nodeOutputs, $now);

        return [
            'output' => $result->nodeOutputs,
            'succeeded' => $result->state === RunState::Succeeded,
            'paused' => false,
            'status' => $result->state->value,
        ];
    }

    /**
     * Options and root for a child run: the parent's metadata, queue and
     * limits, and a root derived from the parent's root + node + item index
     * (UUID-shaped, deterministic) — so a retry that respawns the child gives
     * its nodes the same idempotency keys.
     *
     * @return array{0: FlowExecutionOptions, 1: string}
     */
    private function childLineage(string $parentRunId, string $parentNodeId, int $childIndex): array
    {
        $parent = $this->store->runs()->find($parentRunId);
        $parentRoot = $parent !== null && is_string($parent->root_run_id) && $parent->root_run_id !== '' ? $parent->root_run_id : $parentRunId;
        $limits = $parent !== null && is_array($parent->limits) ? $parent->limits : [];

        $options = FlowExecutionOptions::make(
            maxSteps: isset($limits['max_steps']) && is_int($limits['max_steps']) ? $limits['max_steps'] : null,
            maxFanOut: isset($limits['max_fan_out']) && is_int($limits['max_fan_out']) ? $limits['max_fan_out'] : null,
            metadata: $parent !== null && is_array($parent->metadata) ? $parent->metadata : [],
            queue: $parent?->queue,
        );

        $hash = hash('sha256', $parentRoot.'|'.$parentNodeId.'|'.$childIndex);
        $root = sprintf('%s-%s-%s-%s-%s', substr($hash, 0, 8), substr($hash, 8, 4), substr($hash, 12, 4), substr($hash, 16, 4), substr($hash, 20, 12));

        return [$options, $root];
    }
}
