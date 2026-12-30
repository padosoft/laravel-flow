<?php

declare(strict_types=1);

namespace Padosoft\LaravelFlow\Embedded;

use Padosoft\LaravelFlow\Contracts\TenantStamp;

/**
 * Default stamp: no tenant. Owned-store deployments keep this binding.
 *
 * @api
 */
final class NullTenantStamp implements TenantStamp
{
    public function tenantKey(): string
    {
        return 'org_id';
    }

    public function tenantId(): ?string
    {
        return null;
    }
}
