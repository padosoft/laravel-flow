<?php

declare(strict_types=1);

namespace Padosoft\LaravelFlow\Contracts;

use Padosoft\LaravelFlow\FlowContext;

/**
 * Resolves a condition leaf's `field` to its value for the `flow.conditions`
 * node (config `laravel-flow.conditions.field_resolver`). `$input` is the
 * data the node evaluates (its `in` input, or the run input when unwired);
 * `$context` carries the run id, definition name, run input and dry-run flag.
 *
 * @api
 */
interface ConditionFieldResolver
{
    /**
     * @param  array<mixed>  $input
     */
    public function value(string $field, array $input, FlowContext $context): mixed;
}
