<?php

declare(strict_types=1);

namespace Padosoft\LaravelFlow\Exceptions;

use Padosoft\LaravelFlow\FlowExecutionOptions;

/**
 * A run hit one of its limits ({@see FlowExecutionOptions::$maxSteps},
 * {@see FlowExecutionOptions::$maxFanOut} or the
 * `laravel-flow.limits.*` defaults). Recorded as the error of the node that
 * would have exceeded it; the run fails.
 *
 * @api
 */
final class FlowLimitExceededException extends FlowExecutionException
{
    public const MAX_STEPS = 'max_steps';

    public const MAX_FAN_OUT = 'max_fan_out';

    /**
     * @param  'max_steps'|'max_fan_out'|string  $limit
     */
    public function __construct(
        public readonly string $limit,
        public readonly int $max,
        ?int $actual = null,
    ) {
        parent::__construct($limit === self::MAX_FAN_OUT
            ? sprintf('Run limit max_fan_out exceeded: %s items, at most %d allowed.', $actual === null ? 'more' : (string) $actual, $max)
            : sprintf('Run limit max_steps exceeded: at most %d nodes may run.', $max));
    }
}
