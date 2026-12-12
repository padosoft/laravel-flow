<?php

declare(strict_types=1);

namespace Padosoft\LaravelFlow\Events;

/**
 * A graph node succeeded (emitted once, after the node row is written).
 *
 * @api
 */
final readonly class NodeSucceeded
{
    /**
     * @param  array<string, mixed>  $metadata  run metadata
     */
    public function __construct(
        public string $runId,
        public string $nodeId,
        public string $nodeType,
        public array $metadata,
        public int $attempts,
        public ?int $durationMs,
    ) {}
}
