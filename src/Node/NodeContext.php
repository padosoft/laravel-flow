<?php

declare(strict_types=1);

namespace Padosoft\LaravelFlow\Node;

use Padosoft\LaravelFlow\Contracts\ExecutionContextResolver;
use Padosoft\LaravelFlow\FlowExecutionOptions;

/**
 * Readonly execution context handed to every node handler.
 * `$inputs` is keyed by input port key and already validated.
 *
 * `$queued` is true when the node is running on the queued executor (a per-node
 * job) and false on the synchronous graph runner. Ordinary nodes ignore it;
 * fan-out/sub-flow control nodes use it to choose between suspending and spawning
 * child runs (queued) versus running children inline (sync).
 *
 * @api
 */
final class NodeContext
{
    /**
     * `$runInput` is the run's original input, `$executionContext` the host
     * context captured when the run started (e.g. the tenant, see
     * {@see ExecutionContextResolver}),
     * `$metadata` the run metadata from
     * {@see FlowExecutionOptions::$metadata}, and
     * `$idempotencyKey` a key that stays identical for this node across the
     * original run and every retry of it — use it to make side effects
     * idempotent. `$maxFanOut` is the run's fan-out limit (null = none),
     * enforced by the foreach/map control nodes.
     *
     * @param  array<string, mixed>  $inputs
     * @param  array<string, mixed>  $runInput
     * @param  array<string, mixed>  $executionContext
     * @param  array<string, mixed>  $metadata
     */
    public function __construct(
        public readonly string $flowRunId,
        public readonly string $definitionName,
        public readonly string $nodeId,
        public readonly array $inputs,
        public readonly bool $dryRun = false,
        public readonly bool $queued = false,
        public readonly array $runInput = [],
        public readonly array $executionContext = [],
        public readonly array $metadata = [],
        public readonly string $idempotencyKey = '',
        public readonly ?int $maxFanOut = null,
    ) {}
}
