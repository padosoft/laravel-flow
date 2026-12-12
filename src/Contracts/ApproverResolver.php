<?php

declare(strict_types=1);

namespace Padosoft\LaravelFlow\Contracts;

/**
 * Binds a `flow.approval` gate to the people allowed to decide it. The host
 * implements it (config `laravel-flow.approval.approver_resolver`); `$config`
 * is the gate node's `GraphNode::$config`, read from the run's pinned graph.
 *
 * @api
 */
interface ApproverResolver
{
    /**
     * Who may decide the gate, stored on `flow_approvals.approvers` when it
     * pauses and announced by `Events\ApprovalRequested`.
     *
     * @param  array<string, mixed>  $config
     * @return list<array{type: string, id: string}>
     */
    public function approversFor(string $runId, string $nodeId, array $config): array;

    /**
     * Checked by resume/reject (plain token or hash) BEFORE the token is
     * consumed: false throws `ApproverNotAllowedException` and the token stays
     * pending for the rightful approver.
     *
     * @param  array<string, mixed>  $actor  the `$actor` passed to resume/reject
     * @param  array<string, mixed>  $config
     */
    public function canApprove(array $actor, string $runId, string $nodeId, array $config): bool;
}
