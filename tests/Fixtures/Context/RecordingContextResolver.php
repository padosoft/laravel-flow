<?php

declare(strict_types=1);

namespace Padosoft\LaravelFlow\Tests\Fixtures\Context;

use Closure;
use Illuminate\Support\Facades\Config;
use Illuminate\Support\Facades\DB;
use Padosoft\LaravelFlow\Contracts\ExecutionContextResolver;

/**
 * Test resolver: capture() returns the static $captured array; restore()
 * records every context it is asked to restore and, when the context carries
 * a `connection`, switches `database.default` to it for the callback.
 */
final class RecordingContextResolver implements ExecutionContextResolver
{
    /** @var array<string, mixed> */
    public static array $captured = [];

    /** @var list<array<string, mixed>> */
    public static array $restored = [];

    public static function reset(): void
    {
        self::$captured = [];
        self::$restored = [];
    }

    public function capture(): array
    {
        return self::$captured;
    }

    public function restore(array $context, Closure $callback): mixed
    {
        self::$restored[] = $context;

        $connection = $context['connection'] ?? null;

        if (! is_string($connection)) {
            return $callback();
        }

        $previous = Config::get('database.default');
        Config::set('database.default', $connection);
        DB::setDefaultConnection($connection);

        try {
            return $callback();
        } finally {
            Config::set('database.default', $previous);
            DB::setDefaultConnection((string) $previous);
        }
    }
}
