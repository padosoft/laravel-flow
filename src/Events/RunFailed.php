<?php

declare(strict_types=1);

namespace Padosoft\LaravelFlow\Events;

/**
 * A graph run finished failed (failed, partially succeeded or dead-lettered),
 * emitted once. `$failedNodeId` is the first failed node in topological
 * order, `$error` its already-redacted error message.
 *
 * @api
 */
final readonly class RunFailed
{
    /**
     * @param  array<string, mixed>  $metadata
     */
    public function __construct(
        public string $runId,
        public string $definitionName,
        public ?int $definitionVersion,
        public array $metadata,
        public bool $dryRun,
        public ?string $failedNodeId,
        public ?string $error,
    ) {}
}
