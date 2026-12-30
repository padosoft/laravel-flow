<?php

declare(strict_types=1);

namespace Padosoft\LaravelFlow\Contracts;

/**
 * Chooses which {@see HostApprovalGate} a paused node uses. Different nodes
 * of the same run may resolve to different gates (for example a proposals
 * queue on one node and an ApprovalGate on another).
 *
 * Resolution order: node config `approval_gate`, then node type, then the
 * resolver default.
 *
 * @api
 */
interface ApprovalGateResolver
{
    /**
     * @param  array<string, mixed>  $nodeConfig
     */
    public function resolve(string $nodeType, string $nodeId, array $nodeConfig): HostApprovalGate;
}
