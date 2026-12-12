<?php

declare(strict_types=1);

namespace Padosoft\LaravelFlow\Events;

/**
 * A pending approval token passed its expiry and was marked expired (on the
 * first read or decision attempt after the deadline).
 *
 * @api
 */
final readonly class ApprovalExpired
{
    public function __construct(
        public string $runId,
        public string $nodeId,
    ) {}
}
