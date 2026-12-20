<?php

declare(strict_types=1);

namespace Padosoft\LaravelFlow\Exceptions;

use Padosoft\LaravelFlow\Input\InputSchema;

/**
 * The run input does not satisfy the definition's {@see InputSchema}.
 *
 * `errors()` maps each offending field key to ONE error code (see the
 * constants). The message lists the keys and codes only — never the values
 * the caller sent, so it is safe to log and to show back to whoever
 * launched the run.
 *
 * @api
 */
final class InputSchemaViolationException extends FlowInputException
{
    public const REQUIRED = 'required';

    public const TYPE = 'type';

    public const FORMAT = 'format';

    public const ENUM = 'enum';

    public const MIN = 'min';

    public const MAX = 'max';

    public const MAX_LENGTH = 'max_length';

    public const RANGE = 'range';

    /**
     * @param  array<string, string>  $errors  field key => error code
     */
    public function __construct(private readonly array $errors)
    {
        $parts = [];

        foreach ($errors as $key => $code) {
            $parts[] = sprintf('%s (%s)', $key, $code);
        }

        parent::__construct(sprintf(
            'The run input does not match the input schema: %s.',
            $parts === [] ? 'invalid input' : implode(', ', $parts),
        ));
    }

    /**
     * @return array<string, string> field key => error code
     */
    public function errors(): array
    {
        return $this->errors;
    }
}
