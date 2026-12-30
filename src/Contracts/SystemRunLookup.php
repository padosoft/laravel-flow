<?php

declare(strict_types=1);

namespace Padosoft\LaravelFlow\Contracts;

use Padosoft\LaravelFlow\Models\FlowRunRecord;

/**
 * Declared system read used by sweepers that run outside a tenant request.
 *
 * {@see RunRepository::find()} stays tenant-scoped in embedded mode. A sweeper
 * that must recover `execution_context` and the tenant id implements this
 * lookup so the filter is skipped only on this explicit path.
 *
 * @api
 */
interface SystemRunLookup
{
    public function findForSystem(string $runId): ?FlowRunRecord;
}
