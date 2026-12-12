<?php

declare(strict_types=1);

namespace Padosoft\LaravelFlow\Events;

use DateTimeImmutable;

/**
 * A `flow.approval` gate paused and issued its token (emitted after the node
 * row is written). The plain token is never carried.
 *
 * @api
 */
final readonly class ApprovalRequested
{
    /**
     * @param  list<array{type: string, id: string}>  $approvers  from ApproverResolver::approversFor(); [] = token holder
     */
    public function __construct(
        public string $runId,
        public string $nodeId,
        public array $approvers,
        public ?DateTimeImmutable $expiresAt,
    ) {}
}
