<?php

declare(strict_types=1);

namespace Padosoft\LaravelFlow\Events;

/**
 * A graph node ran past its timeout and ended `timed_out`.
 *
 * @api
 */
final readonly class NodeTimedOut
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
        public int $seconds,
    ) {}
}
