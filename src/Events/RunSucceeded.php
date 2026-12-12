<?php

declare(strict_types=1);

namespace Padosoft\LaravelFlow\Events;

/**
 * Graph run lifecycle event, emitted once per transition (also on the queued
 * executor, after the transition is committed).
 *
 * @api
 */
final readonly class RunSucceeded
{
    /**
     * @param  array<string, mixed>  $metadata  run metadata (FlowExecutionOptions::$metadata)
     */
    public function __construct(
        public string $runId,
        public string $definitionName,
        public ?int $definitionVersion,
        public array $metadata,
        public bool $dryRun,
    ) {}
}
