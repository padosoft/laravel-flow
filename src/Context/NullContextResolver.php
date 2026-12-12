<?php

declare(strict_types=1);

namespace Padosoft\LaravelFlow\Context;

use Closure;
use Padosoft\LaravelFlow\Contracts\ExecutionContextResolver;

/**
 * Default resolver for single-tenant hosts: captures nothing and restores by
 * simply running the callback.
 *
 * @api
 */
final class NullContextResolver implements ExecutionContextResolver
{
    public function capture(): array
    {
        return [];
    }

    public function restore(array $context, Closure $callback): mixed
    {
        return $callback();
    }
}
