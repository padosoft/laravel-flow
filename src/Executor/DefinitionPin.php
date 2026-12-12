<?php

declare(strict_types=1);

namespace Padosoft\LaravelFlow\Executor;

/**
 * The stored definition version a run executes, written on
 * `flow_runs.definition_version` / `definition_checksum`.
 *
 * @internal
 */
final readonly class DefinitionPin
{
    public function __construct(
        public int $version,
        public string $checksum,
    ) {}
}
