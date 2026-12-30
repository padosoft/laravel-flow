<?php

declare(strict_types=1);

namespace Padosoft\LaravelFlow\Embedded;

use Illuminate\Contracts\Container\Container;
use Padosoft\LaravelFlow\Contracts\TenantStamp;

/**
 * Copies tenant / domain ids carried on a job onto the process stamp
 * before the first query.
 *
 * @internal
 */
final class JobTenant
{
    /**
     * @param  array<string, mixed>  $executionContext
     */
    public static function activate(Container $container, array $executionContext, ?string $tenantId = null): void
    {
        $stamp = $container->make(TenantStamp::class);

        if (! $stamp instanceof ArrayTenantStamp) {
            return;
        }

        $fromContext = null;

        foreach (['tenant', 'org_id', $stamp->tenantKey()] as $key) {
            if (isset($executionContext[$key]) && is_string($executionContext[$key]) && $executionContext[$key] !== '') {
                $fromContext = $executionContext[$key];

                break;
            }
        }

        $stamp->setTenantId($tenantId ?? $fromContext);
    }
}
