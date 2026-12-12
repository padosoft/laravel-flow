<?php

declare(strict_types=1);

namespace Padosoft\LaravelFlow\Conditions;

use Carbon\CarbonImmutable;
use Closure;
use DateTimeInterface;
use Throwable;

/**
 * Pure evaluator of nested AND/OR condition groups.
 *
 *     Group = {"op": "and"|"or", "items": list<Group|Leaf>}   (max depth 3, the root is level 1)
 *     Leaf  = {"field": string, "operator": string, "value": mixed}
 *
 * The field values come from `$valueOf(string $field): mixed`, called lazily
 * (AND/OR short-circuit). A structural error throws {@see InvalidConditionException};
 * a missing value or an incompatible type only makes the leaf FALSE (the one
 * exception is `is_empty`, true for a missing value).
 *
 * @api
 */
final class ConditionEvaluator
{
    public const MAX_DEPTH = 3;

    /** @var list<string> */
    public const OPERATORS = [
        'eq', 'neq', 'in', 'not_in', 'gt', 'gte', 'lt', 'lte', 'between', 'not_between',
        'contains', 'starts_with', 'before', 'after', 'within_days', 'is_true', 'is_false', 'is_empty',
    ];

    /**
     * @param  array<mixed>  $group
     * @param  Closure(string): mixed  $valueOf
     *
     * @throws InvalidConditionException
     */
    public static function evaluate(array $group, Closure $valueOf): bool
    {
        self::validate($group);

        return self::evaluateGroup($group, $valueOf);
    }

    /**
     * @param  array<mixed>  $group
     *
     * @throws InvalidConditionException
     */
    public static function validate(array $group): void
    {
        self::validateGroup($group, 1, 'group');
    }

    /**
     * @param  array<mixed>  $group
     */
    private static function validateGroup(array $group, int $depth, string $path): void
    {
        if ($depth > self::MAX_DEPTH) {
            throw new InvalidConditionException(sprintf('Condition %s is nested deeper than %d levels.', $path, self::MAX_DEPTH));
        }

        $op = $group['op'] ?? null;

        if ($op !== 'and' && $op !== 'or') {
            throw new InvalidConditionException(sprintf('Condition %s.op must be "and" or "or".', $path));
        }

        $items = $group['items'] ?? null;

        if (! is_array($items) || ! array_is_list($items) || $items === []) {
            throw new InvalidConditionException(sprintf('Condition %s.items must be a non-empty list.', $path));
        }

        foreach ($items as $index => $item) {
            $itemPath = sprintf('%s.items[%d]', $path, $index);

            if (! is_array($item)) {
                throw new InvalidConditionException(sprintf('Condition %s must be a group or a leaf.', $itemPath));
            }

            if (array_key_exists('op', $item) || array_key_exists('items', $item)) {
                self::validateGroup($item, $depth + 1, $itemPath);

                continue;
            }

            self::validateLeaf($item, $itemPath);
        }
    }

    /**
     * @param  array<mixed>  $leaf
     */
    private static function validateLeaf(array $leaf, string $path): void
    {
        $field = $leaf['field'] ?? null;

        if (! is_string($field) || trim($field) === '') {
            throw new InvalidConditionException(sprintf('Condition %s.field must be a non-empty string.', $path));
        }

        $operator = $leaf['operator'] ?? null;

        if (! is_string($operator) || ! in_array($operator, self::OPERATORS, true)) {
            throw new InvalidConditionException(sprintf(
                'Condition %s.operator [%s] is unknown; allowed: %s.',
                $path,
                is_scalar($operator) ? (string) $operator : get_debug_type($operator),
                implode(', ', self::OPERATORS),
            ));
        }

        $value = $leaf['value'] ?? null;

        $valid = match ($operator) {
            'between', 'not_between' => is_array($value) && array_is_list($value) && count($value) === 2
                && is_numeric($value[0]) && is_numeric($value[1]),
            'in', 'not_in' => is_array($value) && array_is_list($value),
            'within_days' => is_int($value) && $value >= 0,
            'gt', 'gte', 'lt', 'lte' => is_numeric($value),
            'contains', 'starts_with' => is_string($value) && $value !== '',
            'before', 'after' => is_string($value) && self::date($value) !== null,
            default => true,
        };

        if (! $valid) {
            throw new InvalidConditionException(sprintf('Condition %s.value is not valid for operator [%s].', $path, $operator));
        }
    }

    /**
     * @param  array<mixed>  $group
     * @param  Closure(string): mixed  $valueOf
     */
    private static function evaluateGroup(array $group, Closure $valueOf): bool
    {
        $any = $group['op'] === 'or';
        /** @var list<array<mixed>> $items */
        $items = $group['items'];

        foreach ($items as $item) {
            $result = array_key_exists('op', $item)
                ? self::evaluateGroup($item, $valueOf)
                : self::evaluateLeaf($item, $valueOf);

            if ($result === $any) {
                return $any;
            }
        }

        return ! $any;
    }

    /**
     * @param  array<mixed>  $leaf
     * @param  Closure(string): mixed  $valueOf
     */
    private static function evaluateLeaf(array $leaf, Closure $valueOf): bool
    {
        /** @var string $field */
        $field = $leaf['field'];
        /** @var string $operator */
        $operator = $leaf['operator'];
        $value = $leaf['value'] ?? null;
        $actual = $valueOf($field);

        if ($operator === 'is_empty') {
            return $actual === null || $actual === [] || (is_string($actual) && trim($actual) === '');
        }

        if ($actual === null) {
            return false;
        }

        return match ($operator) {
            'eq' => self::normalize($actual) === self::normalize($value),
            'neq' => self::normalize($actual) !== self::normalize($value),
            'in' => self::inList($actual, $value),
            'not_in' => is_array($value) && ! self::inList($actual, $value),
            'gt' => self::compare($actual, $value, static fn (float $a, float $b): bool => $a > $b),
            'gte' => self::compare($actual, $value, static fn (float $a, float $b): bool => $a >= $b),
            'lt' => self::compare($actual, $value, static fn (float $a, float $b): bool => $a < $b),
            'lte' => self::compare($actual, $value, static fn (float $a, float $b): bool => $a <= $b),
            'between' => self::between($actual, $value) === true,
            'not_between' => self::between($actual, $value) === false,
            'contains' => is_string($actual) && is_string($value) && str_contains($actual, $value),
            'starts_with' => is_string($actual) && is_string($value) && str_starts_with($actual, $value),
            'before' => self::dates($actual, $value, static fn (CarbonImmutable $a, CarbonImmutable $b): bool => $a->lessThan($b)),
            'after' => self::dates($actual, $value, static fn (CarbonImmutable $a, CarbonImmutable $b): bool => $a->greaterThan($b)),
            'within_days' => self::withinDays($actual, $value),
            'is_true' => $actual === true,
            'is_false' => $actual === false,
            default => false,
        };
    }

    private static function normalize(mixed $value): mixed
    {
        if (is_string($value) && preg_match('/^-?\d+$/', $value) === 1 && (string) (int) $value === $value) {
            return (int) $value;
        }

        return $value;
    }

    private static function inList(mixed $actual, mixed $list): bool
    {
        if (! is_array($list)) {
            return false;
        }

        $actual = self::normalize($actual);

        foreach ($list as $item) {
            if (self::normalize($item) === $actual) {
                return true;
            }
        }

        return false;
    }

    /**
     * @param  Closure(float, float): bool  $test
     */
    private static function compare(mixed $actual, mixed $value, Closure $test): bool
    {
        if (! self::isNumber($actual) || ! self::isNumber($value)) {
            return false;
        }

        return $test((float) $actual, (float) $value);
    }

    /**
     * True inside [min, max], false outside, null when not comparable.
     */
    private static function between(mixed $actual, mixed $range): ?bool
    {
        if (! self::isNumber($actual) || ! is_array($range) || count($range) !== 2) {
            return null;
        }

        [$min, $max] = array_values($range);

        if (! self::isNumber($min) || ! self::isNumber($max)) {
            return null;
        }

        $n = (float) $actual;

        return $n >= (float) $min && $n <= (float) $max;
    }

    private static function isNumber(mixed $value): bool
    {
        return (is_int($value) || is_float($value) || is_string($value)) && is_numeric($value);
    }

    /**
     * @param  Closure(CarbonImmutable, CarbonImmutable): bool  $test
     */
    private static function dates(mixed $actual, mixed $value, Closure $test): bool
    {
        $a = self::date($actual);
        $b = self::date($value);

        return $a !== null && $b !== null && $test($a, $b);
    }

    private static function withinDays(mixed $actual, mixed $days): bool
    {
        $date = self::date($actual);

        if ($date === null || ! is_int($days) || $days < 0) {
            return false;
        }

        $today = CarbonImmutable::now()->startOfDay();
        $day = $date->startOfDay();

        return $day->greaterThanOrEqualTo($today) && $day->lessThanOrEqualTo($today->addDays($days));
    }

    private static function date(mixed $value): ?CarbonImmutable
    {
        if ($value instanceof DateTimeInterface) {
            return CarbonImmutable::instance($value);
        }

        if (! is_string($value) || trim($value) === '') {
            return null;
        }

        try {
            return CarbonImmutable::parse($value);
        } catch (Throwable) {
            return null;
        }
    }
}
