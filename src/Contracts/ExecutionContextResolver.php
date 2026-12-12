<?php

declare(strict_types=1);

namespace Padosoft\LaravelFlow\Contracts;

use Closure;

/**
 * Carries the host's execution context (typically the tenant) from the place
 * a run is started to every job that later works on it.
 *
 * {@see self::capture()} runs once, when a run is started (dispatch, sync run,
 * retry); the array it returns is stored on `flow_runs.execution_context` and
 * travels inside every job payload. Each job then runs its whole body inside
 * {@see self::restore()} — BEFORE its first query — so a multi-database tenant
 * host reads and writes the right database. The context is never re-read from
 * the database to decide which database to read.
 *
 * Bind your implementation with `config('laravel-flow.context_resolver')`.
 *
 * @api
 */
interface ExecutionContextResolver
{
    /**
     * The current context as plain JSON-encodable data, e.g. `['tenant' => 'acme']`.
     *
     * @return array<string, mixed>
     */
    public function capture(): array;

    /**
     * Activate $context, run $callback, then put the previous context back.
     *
     * @param  array<string, mixed>  $context
     */
    public function restore(array $context, Closure $callback): mixed;
}
