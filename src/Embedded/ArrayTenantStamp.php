<?php

declare(strict_types=1);

namespace Padosoft\LaravelFlow\Embedded;

use Padosoft\LaravelFlow\Contracts\ExecutionContextResolver;
use Padosoft\LaravelFlow\Contracts\TenantStamp;

/**
 * Process-local tenant stamp. The host {@see ExecutionContextResolver}
 * sets the current tenant in restore() before any query.
 *
 * @api
 */
final class ArrayTenantStamp implements TenantStamp
{
    private ?string $tenantId = null;

    public function __construct(
        private readonly string $tenantKey = 'org_id',
    ) {}

    public function tenantKey(): string
    {
        return $this->tenantKey;
    }

    public function tenantId(): ?string
    {
        return $this->tenantId;
    }

    public function setTenantId(?string $tenantId): void
    {
        $this->tenantId = $tenantId !== null && $tenantId !== '' ? $tenantId : null;
    }
}
