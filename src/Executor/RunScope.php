<?php

declare(strict_types=1);

namespace Padosoft\LaravelFlow\Executor;

use Padosoft\LaravelFlow\Node\NodeContext;

/**
 * Run-level data every node of a run shares: the run input, the host
 * execution context captured at start, the run metadata and the root run of
 * its retry chain. Built by the sync runner and carried by queued jobs, then
 * handed to {@see NodeExecutor} to populate {@see NodeContext}.
 *
 * @internal
 */
final readonly class RunScope
{
    /**
     * @param  array<string, mixed>  $runInput
     * @param  array<string, mixed>  $executionContext
     * @param  array<string, mixed>  $metadata
     */
    public function __construct(
        public array $runInput = [],
        public array $executionContext = [],
        public array $metadata = [],
        public ?string $rootRunId = null,
        public ?int $maxFanOut = null,
    ) {}
}
