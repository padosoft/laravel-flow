<?php

declare(strict_types=1);

namespace Padosoft\LaravelFlow\Embedded;

use Illuminate\Contracts\Config\Repository as ConfigRepository;

/**
 * Reads the opt-in persistence mode. `owned` (default) is Flow 3.1.
 *
 * @internal
 */
final class EmbeddedMode
{
    public const OWNED = 'owned';

    public const EMBEDDED = 'embedded';

    public static function isEmbedded(?ConfigRepository $config = null): bool
    {
        $config ??= app(ConfigRepository::class);
        $mode = $config->get('laravel-flow.persistence.mode', self::OWNED);

        return is_string($mode) && strtolower($mode) === self::EMBEDDED;
    }

    public static function tenantKey(?ConfigRepository $config = null): string
    {
        $config ??= app(ConfigRepository::class);
        $key = $config->get('laravel-flow.persistence.tenant_key', 'org_id');

        return is_string($key) && $key !== '' ? $key : 'org_id';
    }
}
