<?php

declare(strict_types=1);

namespace Padosoft\LaravelFlow\Conditions;

use Padosoft\LaravelFlow\Exceptions\FlowInputException;

/**
 * A condition group is malformed (operator, depth, items or value shape).
 *
 * @api
 */
final class InvalidConditionException extends FlowInputException {}
