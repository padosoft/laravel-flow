<?php

declare(strict_types=1);

namespace Padosoft\LaravelFlow\Embedded;

use Illuminate\Contracts\Config\Repository as ConfigRepository;
use Illuminate\Support\Facades\DB;
use Padosoft\LaravelFlow\Exceptions\PersistenceUnavailableException;

/**
 * Resolves the optional BYPASSRLS connection used by timer sweeps.
 *
 * @internal
 */
final class SystemConnection
{
    public static function name(?ConfigRepository $config = null): ?string
    {
        $config ??= app(ConfigRepository::class);
        $name = $config->get('laravel-flow.embedded.system_connection');

        return is_string($name) && $name !== '' ? $name : null;
    }

    public static function rowSecurityRequiresSystemConnection(?string $connection): bool
    {
        $db = DB::connection($connection);

        if ($db->getDriverName() !== 'pgsql') {
            return false;
        }

        $rows = $db->select(
            "select c.relrowsecurity, c.relforcerowsecurity
             from pg_class c
             join pg_namespace n on n.oid = c.relnamespace
             where n.nspname = current_schema()
               and c.relname in ('flow_runs', 'flow_run_nodes')",
        );

        foreach ($rows as $row) {
            if ((bool) ($row->relrowsecurity ?? false) || (bool) ($row->relforcerowsecurity ?? false)) {
                return true;
            }
        }

        return false;
    }

    public static function assertSweepCanSeeTimers(?string $storeConnection, ?ConfigRepository $config = null): void
    {
        if (! EmbeddedMode::isEmbedded($config)) {
            return;
        }

        if (! self::rowSecurityRequiresSystemConnection($storeConnection)) {
            return;
        }

        $system = self::name($config);

        if ($system === null) {
            throw new PersistenceUnavailableException(
                'Embedded timer sweep cannot see rows under PostgreSQL row security without laravel-flow.embedded.system_connection. Configure a Laravel connection whose role has BYPASSRLS.',
            );
        }

        if (! self::roleBypassesRowSecurity($system)) {
            throw new PersistenceUnavailableException(
                'laravel-flow.embedded.system_connection must use a PostgreSQL role with BYPASSRLS.',
            );
        }
    }

    public static function roleBypassesRowSecurity(string $connection): bool
    {
        $db = DB::connection($connection);

        if ($db->getDriverName() !== 'pgsql') {
            return true;
        }

        $row = $db->selectOne('select rolbypassrls, rolsuper from pg_roles where rolname = current_user');

        return (bool) ($row->rolbypassrls ?? false) || (bool) ($row->rolsuper ?? false);
    }
}
