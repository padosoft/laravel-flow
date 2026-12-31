<?php

declare(strict_types=1);

namespace Padosoft\LaravelFlow\Executor\Repeat;

use Padosoft\LaravelFlow\Conditions\ConditionEvaluator;
use Padosoft\LaravelFlow\Conditions\InvalidConditionException;
use RuntimeException;

/**
 * Parsed, validated configuration of one `flow.repeat` node.
 *
 * @internal
 */
final readonly class RepeatSpec
{
    public const CARRY_ORIGINAL = 'original';

    public const CARRY_OUTPUT = 'output';

    public const CARRY_MERGE = 'merge';

    public const ON_EXHAUSTED_FAIL = 'fail';

    public const ON_EXHAUSTED_SUCCEED = 'succeed';

    public const ON_CHILD_FAILURE_FAIL = 'fail';

    public const ON_CHILD_FAILURE_ITERATE = 'iterate';

    public const BACKOFF_FIXED = 'fixed';

    public const BACKOFF_EXPONENTIAL = 'exponential';

    /**
     * @param  array<string, mixed>  $input
     * @param  array<mixed>  $until
     * @param  array<string, mixed>|null  $backoff
     */
    public function __construct(
        public string $flow,
        public ?int $version,
        public array $input,
        public array $until,
        public int $maxIterations,
        public int $delaySeconds,
        public ?array $backoff,
        public string $carry,
        public string $onExhausted,
        public string $onChildFailure,
        public bool $includeHistory,
        public int $historyLimit,
    ) {}

    /**
     * @param  array<string, mixed>  $inputs
     */
    public static function fromInputs(array $inputs, int $maxIterationsCap, int $maxDelaySeconds, int $historyLimitCap): self
    {
        $flow = $inputs['flow'] ?? null;

        if (! is_string($flow) || $flow === '') {
            throw new RuntimeException('flow.repeat requires a non-empty "flow" config value.');
        }

        $maxIterations = $inputs['maxIterations'] ?? null;

        if (! is_numeric($maxIterations) || (int) $maxIterations < 1) {
            throw new RuntimeException('flow.repeat requires "maxIterations" to be an integer >= 1.');
        }

        $maxIterations = (int) $maxIterations;

        if ($maxIterations > $maxIterationsCap) {
            throw new RuntimeException(sprintf('flow.repeat maxIterations [%d] exceeds the configured cap [%d].', $maxIterations, $maxIterationsCap));
        }

        $until = $inputs['until'] ?? null;

        if (! is_array($until)) {
            throw new RuntimeException('flow.repeat requires an "until" condition group.');
        }

        try {
            ConditionEvaluator::validate($until);
        } catch (InvalidConditionException $e) {
            throw new RuntimeException('flow.repeat until: '.$e->getMessage(), previous: $e);
        }

        $input = $inputs['input'] ?? [];
        $input = is_array($input) ? $input : ['value' => $input];

        $delaySeconds = $inputs['delaySeconds'] ?? 0;
        $delaySeconds = is_numeric($delaySeconds) ? (int) $delaySeconds : 0;

        if ($delaySeconds < 0) {
            throw new RuntimeException('flow.repeat delaySeconds must be >= 0.');
        }

        $backoff = $inputs['backoff'] ?? null;

        if ($backoff !== null && $delaySeconds > 0) {
            throw new RuntimeException('flow.repeat accepts delaySeconds or backoff, not both.');
        }

        if ($backoff !== null) {
            if (! is_array($backoff)) {
                throw new RuntimeException('flow.repeat backoff must be an object.');
            }

            $strategy = $backoff['strategy'] ?? self::BACKOFF_FIXED;

            if ($strategy !== self::BACKOFF_FIXED && $strategy !== self::BACKOFF_EXPONENTIAL) {
                throw new RuntimeException('flow.repeat backoff.strategy must be "fixed" or "exponential".');
            }

            $backoffDelay = $backoff['delaySeconds'] ?? null;

            if (! is_numeric($backoffDelay) || (int) $backoffDelay < 0) {
                throw new RuntimeException('flow.repeat backoff.delaySeconds must be an integer >= 0.');
            }

            if ((int) $backoffDelay > $maxDelaySeconds) {
                throw new RuntimeException(sprintf('flow.repeat backoff.delaySeconds [%d] exceeds the configured cap [%d].', (int) $backoffDelay, $maxDelaySeconds));
            }

            $multiplier = $backoff['multiplier'] ?? 2.0;

            if (! is_numeric($multiplier) || (float) $multiplier < 1) {
                throw new RuntimeException('flow.repeat backoff.multiplier must be a number >= 1.');
            }

            $backoffMax = $backoff['maxDelaySeconds'] ?? $maxDelaySeconds;

            if (! is_numeric($backoffMax) || (int) $backoffMax < 0) {
                throw new RuntimeException('flow.repeat backoff.maxDelaySeconds must be an integer >= 0.');
            }

            if ((int) $backoffMax > $maxDelaySeconds) {
                throw new RuntimeException(sprintf('flow.repeat backoff.maxDelaySeconds [%d] exceeds the configured cap [%d].', (int) $backoffMax, $maxDelaySeconds));
            }

            $backoff['strategy'] = $strategy;
            $backoff['delaySeconds'] = (int) $backoffDelay;
            $backoff['multiplier'] = (float) $multiplier;
            $backoff['maxDelaySeconds'] = (int) $backoffMax;
        }

        if ($delaySeconds > $maxDelaySeconds) {
            throw new RuntimeException(sprintf('flow.repeat delaySeconds [%d] exceeds the configured cap [%d].', $delaySeconds, $maxDelaySeconds));
        }

        $carry = $inputs['carry'] ?? self::CARRY_ORIGINAL;

        if (! in_array($carry, [self::CARRY_ORIGINAL, self::CARRY_OUTPUT, self::CARRY_MERGE], true)) {
            throw new RuntimeException('flow.repeat carry must be "original", "output", or "merge".');
        }

        $onExhausted = $inputs['onExhausted'] ?? self::ON_EXHAUSTED_FAIL;

        if (! in_array($onExhausted, [self::ON_EXHAUSTED_FAIL, self::ON_EXHAUSTED_SUCCEED], true)) {
            throw new RuntimeException('flow.repeat onExhausted must be "fail" or "succeed".');
        }

        $onChildFailure = $inputs['onChildFailure'] ?? self::ON_CHILD_FAILURE_FAIL;

        if (! in_array($onChildFailure, [self::ON_CHILD_FAILURE_FAIL, self::ON_CHILD_FAILURE_ITERATE], true)) {
            throw new RuntimeException('flow.repeat onChildFailure must be "fail" or "iterate".');
        }

        $includeHistory = (bool) ($inputs['history'] ?? false);
        $historyLimit = $inputs['historyLimit'] ?? $historyLimitCap;
        $historyLimit = is_numeric($historyLimit) ? (int) $historyLimit : $historyLimitCap;
        $historyLimit = max(1, min($historyLimit, $historyLimitCap));

        $version = isset($inputs['version']) && is_numeric($inputs['version']) && (int) $inputs['version'] > 0
            ? (int) $inputs['version']
            : null;

        return new self(
            flow: $flow,
            version: $version,
            input: $input,
            until: $until,
            maxIterations: $maxIterations,
            delaySeconds: $delaySeconds,
            backoff: is_array($backoff) ? $backoff : null,
            carry: $carry,
            onExhausted: $onExhausted,
            onChildFailure: $onChildFailure,
            includeHistory: $includeHistory,
            historyLimit: $historyLimit,
        );
    }

    public function delayAfterIteration(int $completedIterations): int
    {
        if ($this->backoff === null) {
            return $this->delaySeconds;
        }

        $base = (int) $this->backoff['delaySeconds'];
        $cap = (int) $this->backoff['maxDelaySeconds'];

        if ($this->backoff['strategy'] === self::BACKOFF_FIXED) {
            return min($base, $cap);
        }

        $multiplier = (float) $this->backoff['multiplier'];
        $delay = (int) round($base * ($multiplier ** max(0, $completedIterations - 1)));

        return min(max(0, $delay), $cap);
    }
}
