<?php

declare(strict_types=1);

namespace Padosoft\LaravelFlow\Contracts;

/**
 * Host-owned pause gate used by `flow.approval` in embedded mode.
 *
 * Flow does not write `flow_approvals` as a second decision. The gate
 * returns the host id the run pauses on; the host writes the decision on
 * its own tables and then calls `FlowEngine::resumeFromHostGate()` inside
 * the decision transaction.
 *
 * @api
 */
interface HostApprovalGate
{
    /**
     * Open a pause on the host gate. Must run inside the same transaction
     * as the node-row write. Returns the host gate id stored on the paused
     * node so a later decision can be matched.
     *
     * @param  array<string, mixed>  $request  run id, node id, definition, inputs, node config
     */
    public function request(string $runId, string $nodeId, array $request): string;
}
