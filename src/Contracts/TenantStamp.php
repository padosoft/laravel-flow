<?php

declare(strict_types=1);

namespace Padosoft\LaravelFlow\Contracts;

/**
 * Current tenant written onto Flow rows in embedded mode when the host
 * keeps using the Flow tables. The host's {@see ExecutionContextResolver}
 * restore() must activate the tenant before any query; this stamp is how
 * the Eloquent repositories learn which value to write and to scope
 * idempotency lookups.
 *
 * @api
 */
interface TenantStamp
{
    /**
     * Column name on Flow tables (default `org_id`).
     */
    public function tenantKey(): string;

    /**
     * Current tenant id, or null when no tenant is active. A job without a
     * tenant must not read tenant-scoped rows.
     */
    public function tenantId(): ?string;
}
