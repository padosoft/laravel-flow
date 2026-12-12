<?php

declare(strict_types=1);

namespace Padosoft\LaravelFlow\Conditions;

use Padosoft\LaravelFlow\Contracts\ConditionFieldResolver;
use Padosoft\LaravelFlow\FlowContext;

/**
 * Default resolver: `field` is a dotted path into the evaluated data
 * (`persona.sede.nome`); a missing segment yields null.
 *
 * @api
 */
final class InputPathFieldResolver implements ConditionFieldResolver
{
    public function value(string $field, array $input, FlowContext $context): mixed
    {
        if (array_key_exists($field, $input)) {
            return $input[$field];
        }

        $current = $input;

        foreach (explode('.', $field) as $segment) {
            if (! is_array($current) || ! array_key_exists($segment, $current)) {
                return null;
            }

            $current = $current[$segment];
        }

        return $current;
    }
}
