<?php

declare(strict_types=1);

namespace Padosoft\LaravelFlow\Events;

/**
 * A graph node failed (failed, invalid input or dead-lettered). `$error` is
 * the redacted message — the same text stored on the node row; null when no
 * redactor is configured (persistence disabled), so a raw message never leaks.
 *
 * @api
 */
final readonly class NodeFailed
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
        public ?string $errorClass,
        public ?string $error,
    ) {}
}
