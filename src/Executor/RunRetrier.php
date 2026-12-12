<?php

declare(strict_types=1);

namespace Padosoft\LaravelFlow\Executor;

use Padosoft\LaravelFlow\Exceptions\FlowExecutionException;
use Padosoft\LaravelFlow\Executor\State\NodeState;
use Padosoft\LaravelFlow\Executor\State\RunState;
use Padosoft\LaravelFlow\Graph\GraphDefinition;
use Padosoft\LaravelFlow\Graph\GraphSerializer;
use Padosoft\LaravelFlow\Models\FlowRunNodeRecord;
use Padosoft\LaravelFlow\Models\FlowRunRecord;

/**
 * Plans a retry of a finished graph run: which nodes of the new run start
 * already settled (copied from the source run) and which run again.
 *
 * - retry (no node): every succeeded node is copied, the rest runs again;
 * - retry from a node: that node and its descendants run again, every other
 *   succeeded node is copied;
 * - rerun a node: only that node runs (fed by its predecessors' copied
 *   outputs); every other node is copied when it succeeded, skipped otherwise.
 *
 * @internal
 */
final class RunRetrier
{
    public const MODE_RETRY = 'retry';

    public const MODE_RERUN_NODE = 'rerun_node';

    /**
     * @param  iterable<FlowRunNodeRecord>  $nodeRows
     * @return array{graph: GraphDefinition, seeds: array<string, array{status: string, outputs: array<string, mixed>|null, active_ports: list<string>|null}>}
     */
    public function plan(FlowRunRecord $run, iterable $nodeRows, string $mode, ?string $nodeId): array
    {
        $state = RunState::tryFrom((string) $run->status);

        if ($state === null || ! $state->isTerminal()) {
            throw new FlowExecutionException(sprintf('Run [%s] is [%s]: only a finished run can be retried.', $run->id, $run->status));
        }

        if ($run->engine !== 'graph' || ! is_array($run->graph) || $run->graph === []) {
            throw new FlowExecutionException(sprintf('Run [%s] is not a graph run with a stored graph: it cannot be retried.', $run->id));
        }

        if ($run->definition_version === null) {
            throw new FlowExecutionException(sprintf('Run [%s] is not pinned to a definition version: it cannot be retried.', $run->id));
        }

        $graph = (new GraphSerializer)->fromArray($run->graph);

        if ($nodeId !== null && $graph->node($nodeId) === null) {
            throw new FlowExecutionException(sprintf('Node [%s] does not exist in run [%s].', $nodeId, $run->id));
        }

        /** @var array<string, FlowRunNodeRecord> $rows */
        $rows = [];

        foreach ($nodeRows as $row) {
            $rows[(string) $row->node_id] = $row;
        }

        $succeeded = static fn (string $id): bool => isset($rows[$id]) && $rows[$id]->status === NodeState::Succeeded->value;
        $rerun = $nodeId === null ? [] : [$nodeId => true];
        $descendants = $nodeId === null ? [] : $this->descendants($graph, $nodeId);

        if ($mode === self::MODE_RETRY) {
            $rerun += $descendants;
        }

        if ($mode === self::MODE_RERUN_NODE && $nodeId !== null) {
            foreach ($graph->connections as $wire) {
                if ($wire->targetNodeId === $nodeId && ! $succeeded($wire->sourceNodeId)) {
                    throw new FlowExecutionException(sprintf(
                        'Node [%s] of run [%s] cannot be re-run alone: its predecessor [%s] did not succeed.',
                        $nodeId,
                        $run->id,
                        $wire->sourceNodeId,
                    ));
                }
            }
        }

        $seeds = [];

        foreach ($graph->nodeIds() as $id) {
            if (isset($rerun[$id])) {
                continue;
            }

            if ($succeeded($id)) {
                $row = $rows[$id];
                $seeds[$id] = [
                    'status' => NodeState::Succeeded->value,
                    'outputs' => is_array($row->outputs) ? $row->outputs : null,
                    'active_ports' => is_array($row->active_ports) ? array_values(array_map(strval(...), $row->active_ports)) : null,
                ];

                continue;
            }

            if ($mode === self::MODE_RERUN_NODE) {
                $seeds[$id] = ['status' => NodeState::Skipped->value, 'outputs' => null, 'active_ports' => null];
            }
        }

        // rerunNode: the descendants never run, even when they had succeeded.
        if ($mode === self::MODE_RERUN_NODE) {
            foreach (array_keys($descendants) as $id) {
                $seeds[$id] = ['status' => NodeState::Skipped->value, 'outputs' => null, 'active_ports' => null];
            }
        }

        return ['graph' => $graph, 'seeds' => $seeds];
    }

    /**
     * @return array<string, true>
     */
    private function descendants(GraphDefinition $graph, string $nodeId): array
    {
        $found = [];
        $queue = [$nodeId];

        while ($queue !== []) {
            $current = array_shift($queue);

            foreach ($graph->connections as $wire) {
                if ($wire->sourceNodeId === $current && ! isset($found[$wire->targetNodeId])) {
                    $found[$wire->targetNodeId] = true;
                    $queue[] = $wire->targetNodeId;
                }
            }
        }

        return $found;
    }
}
