<?php

declare(strict_types=1);

namespace Padosoft\LaravelFlow\Executor;

use Padosoft\LaravelFlow\Executor\Nodes\ApprovalGateNode;
use Padosoft\LaravelFlow\Executor\State\NodeState;
use Padosoft\LaravelFlow\Executor\State\RunState;
use Padosoft\LaravelFlow\IssuedApprovalToken;
use Padosoft\LaravelFlow\Node\ProducesRunResponse;

/**
 * Result of a whole {@see GraphRunner::run()}: the run id, the rolled-up run
 * state, each node's terminal state, each succeeded node's output port map, and
 * any per-node error messages. `$approvalTokens` mirrors v1's
 * `FlowRun::$approvalTokens` — the ONE place a plain (unhashed) approval token
 * is available, keyed by the paused {@see ApprovalGateNode}'s
 * node id; storage is hash-only, so this reference is lost once the response
 * returns unless the caller captures it here.
 *
 * `$nodeTypes` (node id => node type, in topological order) and `$response`
 * (the `response` output of the last succeeded node whose handler implements
 * {@see ProducesRunResponse}, null when none) are filled by
 * {@see GraphRunner} for real and dry runs alike; {@see self::effects()} is
 * the per-node preview of a dry run.
 *
 * @api
 */
final readonly class GraphRunResult
{
    /**
     * @param  array<string, NodeState>  $nodeStates
     * @param  array<string, array<string, mixed>>  $nodeOutputs
     * @param  array<string, string>  $errors  node id => error message
     * @param  array<string, IssuedApprovalToken>  $approvalTokens  paused approval-gate node id => its issued token
     * @param  array<string, string>  $nodeTypes  node id => node type, in topological order
     * @param  array<string, mixed>|null  $response  the run's answer to its caller (see {@see ProducesRunResponse})
     */
    public function __construct(
        public string $runId,
        public RunState $state,
        public array $nodeStates,
        public array $nodeOutputs,
        public array $errors,
        public array $approvalTokens = [],
        public array $nodeTypes = [],
        public ?array $response = null,
    ) {}

    /**
     * What each node did (or, in a dry run, would do): one entry per node
     * that reached a state — skipped and blocked nodes included — in
     * topological order. `outputs` is the node's output port map (empty when
     * it did not succeed), `error` its error message.
     *
     * @return list<array{node_id: string, type: string|null, state: string, outputs: array<string, mixed>, error: string|null}>
     */
    public function effects(): array
    {
        $order = array_keys($this->nodeTypes);

        foreach (array_keys($this->nodeStates) as $nodeId) {
            if (! array_key_exists($nodeId, $this->nodeTypes)) {
                $order[] = $nodeId;
            }
        }

        $effects = [];

        foreach ($order as $nodeId) {
            $nodeId = (string) $nodeId;
            $state = $this->nodeStates[$nodeId] ?? null;

            if ($state === null) {
                continue;
            }

            $effects[] = [
                'node_id' => $nodeId,
                'type' => $this->nodeTypes[$nodeId] ?? null,
                'state' => $state->value,
                'outputs' => $this->nodeOutputs[$nodeId] ?? [],
                'error' => $this->errors[$nodeId] ?? null,
            ];
        }

        return $effects;
    }
}
