<?php

declare(strict_types=1);

namespace Padosoft\LaravelFlow\Contracts;

use DateTimeInterface;
use Padosoft\LaravelFlow\Models\FlowApprovalRecord;

/**
 * Optional extension of {@see ApprovalRepository}: also stores who may decide
 * the gate (`flow_approvals.approvers`). A repository without it keeps
 * working; the approvers are then simply not recorded (the decision check
 * itself always goes through {@see ApproverResolver::canApprove()}).
 *
 * @api
 */
interface ApproverAwareApprovalRepository extends ApprovalRepository
{
    /**
     * @param  array<string, mixed>  $payload
     * @param  list<array{type: string, id: string}>  $approvers  [] = token holder
     */
    public function createPending(
        string $id,
        string $runId,
        string $stepName,
        string $tokenHash,
        DateTimeInterface $expiresAt,
        array $payload = [],
        array $approvers = [],
    ): FlowApprovalRecord;
}
