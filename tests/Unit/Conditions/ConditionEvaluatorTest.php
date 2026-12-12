<?php

declare(strict_types=1);

namespace Padosoft\LaravelFlow\Tests\Unit\Conditions;

use Carbon\CarbonImmutable;
use Padosoft\LaravelFlow\Conditions\ConditionEvaluator;
use Padosoft\LaravelFlow\Conditions\InvalidConditionException;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class ConditionEvaluatorTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        CarbonImmutable::setTestNow('2026-12-12 10:00:00');
    }

    protected function tearDown(): void
    {
        CarbonImmutable::setTestNow();
        parent::tearDown();
    }

    /**
     * @param  array<string, mixed>  $leaf
     * @return array<string, mixed>
     */
    private static function group(array ...$items): array
    {
        return ['op' => 'and', 'items' => $items];
    }

    #[DataProvider('operators')]
    public function test_each_operator(string $op, mixed $actual, mixed $value, bool $expected): void
    {
        $group = self::group(['field' => 'x', 'operator' => $op, 'value' => $value]);

        $this->assertSame($expected, ConditionEvaluator::evaluate($group, static fn (string $field): mixed => $actual));
    }

    /**
     * @return iterable<string, array{string, mixed, mixed, bool}>
     */
    public static function operators(): iterable
    {
        yield 'eq true' => ['eq', 3, 3, true];
        yield 'eq integer string' => ['eq', '3', 3, true];
        yield 'eq false' => ['eq', 'a', 'b', false];
        yield 'eq strict' => ['eq', true, 1, false];
        yield 'neq true' => ['neq', 'a', 'b', true];
        yield 'neq false' => ['neq', '7', 7, false];
        yield 'in true' => ['in', 'b', ['a', 'b'], true];
        yield 'in integer string' => ['in', '2', [1, 2], true];
        yield 'in false' => ['in', 'z', ['a', 'b'], false];
        yield 'not_in true' => ['not_in', 'z', ['a', 'b'], true];
        yield 'not_in false' => ['not_in', 'a', ['a', 'b'], false];
        yield 'gt true' => ['gt', 5, 3, true];
        yield 'gt false' => ['gt', 3, 3, false];
        yield 'gt numeric string' => ['gt', '4.5', 4, true];
        yield 'gt non numeric' => ['gt', 'abc', 3, false];
        yield 'gte true' => ['gte', 3, 3, true];
        yield 'gte false' => ['gte', 2, 3, false];
        yield 'lt true' => ['lt', 2, 3, true];
        yield 'lt false' => ['lt', 3, 3, false];
        yield 'lte true' => ['lte', 3, 3, true];
        yield 'lte false' => ['lte', 4, 3, false];
        yield 'between true' => ['between', 5, [1, 10], true];
        yield 'between inclusive' => ['between', 10, [1, 10], true];
        yield 'between false' => ['between', 11, [1, 10], false];
        yield 'not_between true' => ['not_between', 11, [1, 10], true];
        yield 'not_between false' => ['not_between', 5, [1, 10], false];
        yield 'not_between non numeric' => ['not_between', 'x', [1, 10], false];
        yield 'contains true' => ['contains', 'magazzino nord', 'nord', true];
        yield 'contains case sensitive' => ['contains', 'Nord', 'nord', false];
        yield 'contains non string' => ['contains', 12, '1', false];
        yield 'starts_with true' => ['starts_with', 'ABC-1', 'ABC', true];
        yield 'starts_with false' => ['starts_with', 'XABC', 'ABC', false];
        yield 'before true' => ['before', '2026-01-01', '2026-06-01', true];
        yield 'before false' => ['before', '2026-07-01', '2026-06-01', false];
        yield 'before invalid date' => ['before', 'not a date', '2026-06-01', false];
        yield 'after true' => ['after', '2026-07-01T10:00:00+01:00', '2026-06-01', true];
        yield 'after false' => ['after', '2026-01-01', '2026-06-01', false];
        yield 'within_days today' => ['within_days', '2026-12-12', 3, true];
        yield 'within_days last day' => ['within_days', '2026-12-15', 3, true];
        yield 'within_days too late' => ['within_days', '2026-12-16', 3, false];
        yield 'within_days past' => ['within_days', '2026-12-11', 3, false];
        yield 'is_true true' => ['is_true', true, null, true];
        yield 'is_true strict' => ['is_true', 1, null, false];
        yield 'is_false true' => ['is_false', false, null, true];
        yield 'is_false strict' => ['is_false', 0, null, false];
        yield 'is_empty null' => ['is_empty', null, null, true];
        yield 'is_empty blank string' => ['is_empty', '  ', null, true];
        yield 'is_empty empty list' => ['is_empty', [], null, true];
        yield 'is_empty zero is a value' => ['is_empty', 0, null, false];
        yield 'is_empty false' => ['is_empty', 'x', null, false];
    }

    public function test_nested_and_or_three_levels(): void
    {
        $values = ['a' => 1, 'b' => 2, 'c' => 'x'];
        $group = [
            'op' => 'and',
            'items' => [
                ['field' => 'a', 'operator' => 'eq', 'value' => 1],
                [
                    'op' => 'or',
                    'items' => [
                        ['field' => 'b', 'operator' => 'eq', 'value' => 99],
                        ['op' => 'and', 'items' => [
                            ['field' => 'b', 'operator' => 'gte', 'value' => 2],
                            ['field' => 'c', 'operator' => 'in', 'value' => ['x', 'y']],
                        ]],
                    ],
                ],
            ],
        ];

        $this->assertTrue(ConditionEvaluator::evaluate($group, static fn (string $f): mixed => $values[$f] ?? null));

        $values['c'] = 'z';
        $this->assertFalse(ConditionEvaluator::evaluate($group, static fn (string $f): mixed => $values[$f] ?? null));
    }

    public function test_fourth_level_is_rejected(): void
    {
        $leaf = ['field' => 'a', 'operator' => 'eq', 'value' => 1];
        $group = ['op' => 'and', 'items' => [['op' => 'or', 'items' => [['op' => 'and', 'items' => [['op' => 'or', 'items' => [$leaf]]]]]]]];

        $this->expectException(InvalidConditionException::class);
        ConditionEvaluator::validate($group);
    }

    public function test_unknown_operator_is_rejected(): void
    {
        $this->expectException(InvalidConditionException::class);
        ConditionEvaluator::validate(self::group(['field' => 'a', 'operator' => 'like', 'value' => 'x']));
    }

    #[DataProvider('invalidGroups')]
    public function test_invalid_structures_are_rejected(array $group): void
    {
        $this->expectException(InvalidConditionException::class);
        ConditionEvaluator::validate($group);
    }

    /**
     * @return iterable<string, array{array<string, mixed>}>
     */
    public static function invalidGroups(): iterable
    {
        yield 'bad op' => [['op' => 'xor', 'items' => [['field' => 'a', 'operator' => 'eq', 'value' => 1]]]];
        yield 'empty items' => [['op' => 'and', 'items' => []]];
        yield 'between without range' => [self::group(['field' => 'a', 'operator' => 'between', 'value' => 5])];
        yield 'not_between with one bound' => [self::group(['field' => 'a', 'operator' => 'not_between', 'value' => [1]])];
        yield 'blank field' => [self::group(['field' => '', 'operator' => 'eq', 'value' => 1])];
        yield 'in without list' => [self::group(['field' => 'a', 'operator' => 'in', 'value' => 'x'])];
    }

    public function test_evaluate_validates_the_group(): void
    {
        $this->expectException(InvalidConditionException::class);
        ConditionEvaluator::evaluate(['op' => 'xor', 'items' => []], static fn (): mixed => null);
    }

    public function test_missing_field_makes_leaf_false(): void
    {
        $missing = static fn (string $field): mixed => null;

        $this->assertFalse(ConditionEvaluator::evaluate(self::group(['field' => 'a', 'operator' => 'eq', 'value' => 3]), $missing));
        $this->assertFalse(ConditionEvaluator::evaluate(self::group(['field' => 'a', 'operator' => 'neq', 'value' => 3]), $missing));
        $this->assertFalse(ConditionEvaluator::evaluate(self::group(['field' => 'a', 'operator' => 'not_in', 'value' => [3]]), $missing));
    }

    public function test_or_short_circuits_value_lookups(): void
    {
        $asked = [];
        $group = ['op' => 'or', 'items' => [
            ['field' => 'first', 'operator' => 'eq', 'value' => 1],
            ['field' => 'second', 'operator' => 'eq', 'value' => 1],
        ]];

        $this->assertTrue(ConditionEvaluator::evaluate($group, static function (string $field) use (&$asked): mixed {
            $asked[] = $field;

            return 1;
        }));
        $this->assertSame(['first'], $asked);
    }
}
