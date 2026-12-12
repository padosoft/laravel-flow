<?php

declare(strict_types=1);

namespace Padosoft\LaravelFlow\Tests\Fixtures\Conditions;

use Padosoft\LaravelFlow\Contracts\ConditionFieldResolver;
use Padosoft\LaravelFlow\FlowContext;

/**
 * Host-style resolver: `persona.reparto` comes from the run input carried by
 * the FlowContext, not from the node's data.
 */
final class ContextFieldResolver implements ConditionFieldResolver
{
    public function value(string $field, array $input, FlowContext $context): mixed
    {
        if ($field === 'persona.reparto') {
            $persona = $context->input['persona'] ?? null;

            return is_array($persona) ? ($persona['reparto'] ?? null) : null;
        }

        return $input[$field] ?? null;
    }
}
