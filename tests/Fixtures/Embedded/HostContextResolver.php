<?php

declare(strict_types=1);

namespace Padosoft\LaravelFlow\Tests\Fixtures\Embedded;

use Closure;
use Padosoft\LaravelFlow\Contracts\ExecutionContextResolver;
use Padosoft\LaravelFlow\Embedded\ArrayTenantStamp;

final class HostContextResolver implements ExecutionContextResolver
{
    public function __construct(
        private readonly ArrayTenantStamp $stamp,
        private string $orgId = 'org-a',
        private string $domainId = 'story-1',
    ) {}

    public function capture(): array
    {
        return [
            'org_id' => $this->orgId,
            'tenant' => $this->orgId,
            'domain_id' => $this->domainId,
        ];
    }

    public function restore(array $context, Closure $callback): mixed
    {
        $previous = $this->stamp->tenantId();
        $tenant = isset($context['org_id']) && is_string($context['org_id']) ? $context['org_id'] : $this->orgId;
        $this->stamp->setTenantId($tenant);

        try {
            return $callback();
        } finally {
            $this->stamp->setTenantId($previous);
        }
    }

    public function setOrgId(string $orgId): void
    {
        $this->orgId = $orgId;
        $this->stamp->setTenantId($orgId);
    }
}
