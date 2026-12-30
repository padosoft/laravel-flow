<?php

declare(strict_types=1);

namespace Padosoft\LaravelFlow\Embedded;

use Padosoft\LaravelFlow\Exceptions\PersistenceUnavailableException;

/**
 * Embedded mode never skips the tenant filter when the configured column is
 * missing. The caller raises before any query that would otherwise see every
 * tenant.
 *
 * @internal
 */
final class TenantColumnGuard
{
    public static function require(bool $embedded, bool $columnExists, string $table, string $tenantKey): void
    {
        if (! $embedded || $columnExists) {
            return;
        }

        throw new PersistenceUnavailableException(sprintf(
            'Embedded mode requires column [%s] on [%s]. Publish and run the laravel-flow-embedded-migrations tag, or set laravel-flow.persistence.tenant_key to an existing column.',
            $tenantKey,
            $table,
        ));
    }
}
