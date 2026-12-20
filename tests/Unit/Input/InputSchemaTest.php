<?php

declare(strict_types=1);

namespace Padosoft\LaravelFlow\Tests\Unit\Input;

use DateTimeImmutable;
use DateTimeZone;
use InvalidArgumentException;
use Padosoft\LaravelFlow\Exceptions\FlowInputException;
use Padosoft\LaravelFlow\Exceptions\InputSchemaViolationException;
use Padosoft\LaravelFlow\Input\InputSchema;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class InputSchemaTest extends TestCase
{
    /**
     * @param  array<string, mixed>  $field
     * @param  array<string, mixed>  $values
     * @return array<string, mixed>
     */
    private static function validateOne(array $field, array $values): array
    {
        return InputSchema::fromArray([$field])->validate($values);
    }

    /**
     * @param  array<string, mixed>  $field
     */
    private function assertErrorCode(array $field, mixed $value, string $code): void
    {
        try {
            self::validateOne($field, ['f' => $value]);
            $this->fail('Expected InputSchemaViolationException for '.json_encode($value));
        } catch (InputSchemaViolationException $e) {
            $this->assertSame(['f' => $code], $e->errors());
        }
    }

    public function test_empty_schema(): void
    {
        $schema = InputSchema::empty();

        $this->assertTrue($schema->isEmpty());
        $this->assertSame('', $schema->path());
        $this->assertSame([], $schema->fields());
        $this->assertSame(['path' => '', 'fields' => []], $schema->toArray());
        $this->assertSame(['anything' => 1], $schema->applyTo(['anything' => 1]));
        $this->assertTrue(InputSchema::fromArray([])->isEmpty());
    }

    public function test_both_shapes_are_accepted_and_fields_are_normalized(): void
    {
        $list = InputSchema::fromArray([['key' => 'name', 'type' => 'string']]);
        $object = InputSchema::fromArray(['path' => 'data.params', 'fields' => [['key' => 'name', 'type' => 'string', 'label' => 'Name', 'required' => true]]]);

        $this->assertSame('', $list->path());
        $this->assertSame('data.params', $object->path());
        $this->assertSame([[
            'key' => 'name',
            'type' => 'string',
            'required' => false,
            'multiple' => false,
            'label' => null,
            'default' => null,
            'max_length' => 200,
        ]], $list->fields());
        $this->assertSame('Name', $object->fields()[0]['label']);
        $this->assertTrue($object->fields()[0]['required']);
        $this->assertSame(['path' => 'data.params', 'fields' => $object->fields()], $object->toArray());
        $this->assertEquals($object, InputSchema::fromArray($object->toArray()));
    }

    public function test_extra_keys_are_dropped_and_missing_optional_fields_are_null(): void
    {
        $schema = InputSchema::fromArray([
            ['key' => 'name', 'type' => 'string'],
            ['key' => 'count', 'type' => 'integer'],
        ]);

        $this->assertSame(['name' => 'Ada', 'count' => null], $schema->validate(['name' => '  Ada ', 'hack' => 'x', 'nested' => ['y']]));
    }

    public function test_string_rules(): void
    {
        $this->assertSame(['f' => '42'], self::validateOne(['key' => 'f', 'type' => 'string'], ['f' => 42]));
        $this->assertSame(['f' => str_repeat('è', 200)], self::validateOne(['key' => 'f', 'type' => 'string'], ['f' => str_repeat('è', 200)]));
        $this->assertErrorCode(['key' => 'f', 'type' => 'string'], str_repeat('a', 201), 'max_length');
        $this->assertErrorCode(['key' => 'f', 'type' => 'string', 'max_length' => 5], 'abcdef', 'max_length');
        $this->assertErrorCode(['key' => 'f', 'type' => 'string', 'min' => 3], 'ab', 'min');
        $this->assertErrorCode(['key' => 'f', 'type' => 'string', 'max' => 2], 'abc', 'max');
        $this->assertErrorCode(['key' => 'f', 'type' => 'string'], ['a'], 'type');
        $this->assertErrorCode(['key' => 'f', 'type' => 'string'], true, 'type');
    }

    public function test_integer_and_number_rules(): void
    {
        $this->assertSame(['f' => 7], self::validateOne(['key' => 'f', 'type' => 'integer'], ['f' => '7']));
        $this->assertSame(['f' => 7], self::validateOne(['key' => 'f', 'type' => 'integer'], ['f' => 7.0]));
        $this->assertErrorCode(['key' => 'f', 'type' => 'integer'], 7.5, 'type');
        $this->assertErrorCode(['key' => 'f', 'type' => 'integer'], 'seven', 'type');
        $this->assertErrorCode(['key' => 'f', 'type' => 'integer', 'min' => 1], 0, 'min');
        $this->assertErrorCode(['key' => 'f', 'type' => 'integer', 'max' => 10], 11, 'max');

        $this->assertSame(['f' => 2.5], self::validateOne(['key' => 'f', 'type' => 'number'], ['f' => '2.5']));
        $this->assertSame(['f' => 3], self::validateOne(['key' => 'f', 'type' => 'number'], ['f' => 3]));
        $this->assertErrorCode(['key' => 'f', 'type' => 'number'], true, 'type');
        $this->assertErrorCode(['key' => 'f', 'type' => 'number', 'min' => 0.5], 0.4, 'min');
    }

    /**
     * @return iterable<string, array{mixed, bool}>
     */
    public static function booleans(): iterable
    {
        yield 'true' => [true, true];
        yield 'false' => [false, false];
        yield '1' => [1, true];
        yield '0' => [0, false];
        yield '"1"' => ['1', true];
        yield '"0"' => ['0', false];
        yield '"true"' => ['TRUE', true];
        yield '"false"' => ['false', false];
        yield '"si"' => ['si', true];
        yield '"sì"' => ['Sì', true];
        yield '"no"' => ['no', false];
    }

    #[DataProvider('booleans')]
    public function test_boolean_accepted_values(mixed $raw, bool $expected): void
    {
        $this->assertSame(['f' => $expected], self::validateOne(['key' => 'f', 'type' => 'boolean'], ['f' => $raw]));
    }

    public function test_boolean_rejects_other_values(): void
    {
        $this->assertErrorCode(['key' => 'f', 'type' => 'boolean'], 'maybe', 'type');
        $this->assertErrorCode(['key' => 'f', 'type' => 'boolean'], 2, 'type');
    }

    public function test_date_month_and_range_rules(): void
    {
        $this->assertSame(['f' => '2026-02-28'], self::validateOne(['key' => 'f', 'type' => 'date'], ['f' => '2026-02-28']));
        $this->assertErrorCode(['key' => 'f', 'type' => 'date'], '2026-02-30', 'format');
        $this->assertErrorCode(['key' => 'f', 'type' => 'date'], '28/02/2026', 'format');
        $this->assertErrorCode(['key' => 'f', 'type' => 'date'], 20260228, 'type');

        $this->assertSame(['f' => '2026-12'], self::validateOne(['key' => 'f', 'type' => 'month'], ['f' => '2026-12']));
        $this->assertErrorCode(['key' => 'f', 'type' => 'month'], '2026-13', 'format');

        $this->assertSame(
            ['f' => ['from' => '2026-01-01', 'to' => '2026-01-31']],
            self::validateOne(['key' => 'f', 'type' => 'date_range'], ['f' => ['from' => '2026-01-01', 'to' => '2026-01-31', 'extra' => 'x']]),
        );
        $this->assertErrorCode(['key' => 'f', 'type' => 'date_range'], ['from' => '2026-02-01', 'to' => '2026-01-31'], 'range');
        $this->assertErrorCode(['key' => 'f', 'type' => 'date_range'], ['from' => '2026-02-01'], 'format');
        $this->assertErrorCode(['key' => 'f', 'type' => 'date_range'], '2026-02-01', 'type');
    }

    public function test_enum_rules(): void
    {
        $field = ['key' => 'f', 'type' => 'enum', 'options' => ['pdf', 'xlsx']];

        $this->assertSame(['f' => 'xlsx'], self::validateOne($field, ['f' => ' xlsx ']));
        $this->assertErrorCode($field, 'csv', 'enum');
        $this->assertErrorCode($field, ['pdf'], 'type');
    }

    public function test_ref_rules(): void
    {
        $single = ['key' => 'f', 'type' => 'ref', 'ref_type' => 'person'];

        $this->assertSame(['f' => 12], self::validateOne($single, ['f' => 12]));
        $this->assertSame(['f' => 'abc-1'], self::validateOne($single, ['f' => ' abc-1 ']));
        $this->assertErrorCode($single, 0, 'type');
        $this->assertErrorCode($single, -3, 'type');
        $this->assertErrorCode($single, str_repeat('x', 65), 'max_length');
        $this->assertErrorCode($single, 1.5, 'type');

        $multiple = ['key' => 'f', 'type' => 'ref', 'ref_type' => 'person', 'multiple' => true];

        $this->assertSame(['f' => [1, 2, 'x']], self::validateOne($multiple, ['f' => [1, 2, 2, 'x', 'x']]));
        $this->assertErrorCode($multiple, ['a' => 1], 'type');
        $this->assertErrorCode($multiple, [1, 0], 'type');
        $this->assertErrorCode($multiple, range(1, 201), 'max');
        $this->assertErrorCode($multiple + ['max' => 2], [1, 2, 3], 'max');
        $this->assertErrorCode($multiple + ['min' => 2], [1], 'min');
        $this->assertCount(200, self::validateOne($multiple, ['f' => range(1, 200)])['f']);
    }

    public function test_blank_values_take_the_default_or_fail_when_required(): void
    {
        $schema = InputSchema::fromArray([
            ['key' => 'a', 'type' => 'string', 'default' => 'x'],
            ['key' => 'b', 'type' => 'integer', 'required' => true],
            ['key' => 'c', 'type' => 'string', 'required' => true],
            ['key' => 'd', 'type' => 'ref', 'ref_type' => 't', 'multiple' => true, 'required' => true],
            ['key' => 'e', 'type' => 'boolean'],
        ]);

        try {
            $schema->validate(['a' => '', 'b' => null, 'c' => '   ', 'd' => []]);
            $this->fail('Expected InputSchemaViolationException');
        } catch (InputSchemaViolationException $e) {
            $this->assertSame(['b' => 'required', 'c' => 'required', 'd' => 'required'], $e->errors());
        }

        $this->assertSame(['a' => 'x', 'b' => 1, 'c' => 'y', 'd' => [5], 'e' => null], $schema->validate(['b' => 1, 'c' => 'y', 'd' => [5]]));
    }

    public function test_errors_never_carry_the_values(): void
    {
        $secret = 'TOP-SECRET-VALUE-1234';
        $schema = InputSchema::fromArray([
            ['key' => 'code', 'type' => 'enum', 'options' => ['a', 'b']],
            ['key' => 'when', 'type' => 'date'],
        ]);

        try {
            $schema->validate(['code' => $secret, 'when' => $secret]);
            $this->fail('Expected InputSchemaViolationException');
        } catch (InputSchemaViolationException $e) {
            $this->assertSame(['code' => 'enum', 'when' => 'format'], $e->errors());
            $this->assertStringNotContainsString($secret, $e->getMessage());
            $this->assertStringContainsString('code (enum)', $e->getMessage());
            $this->assertInstanceOf(FlowInputException::class, $e);
        }
    }

    /**
     * Fixed "now": Wednesday 2026-12-02 00:30 in Rome = Tuesday 2026-12-01 23:30 UTC.
     *
     * @return iterable<string, array{string, string, mixed}>
     */
    public static function relativeDefaults(): iterable
    {
        yield 'date today' => ['date', 'today', '2026-12-02'];
        yield 'date yesterday' => ['date', 'yesterday', '2026-12-01'];
        yield 'date tomorrow' => ['date', 'tomorrow', '2026-12-03'];
        yield 'date current_month' => ['date', 'current_month', '2026-12-01'];
        yield 'date previous_month' => ['date', 'previous_month', '2026-11-01'];
        yield 'date next_month' => ['date', 'next_month', '2027-01-01'];
        yield 'date current_week' => ['date', 'current_week', '2026-11-30'];
        yield 'date previous_week' => ['date', 'previous_week', '2026-11-23'];
        yield 'date last_7_days' => ['date', 'last_7_days', '2026-11-26'];
        yield 'month current_month' => ['month', 'current_month', '2026-12'];
        yield 'month previous_month' => ['month', 'previous_month', '2026-11'];
        yield 'month current_week' => ['month', 'current_week', '2026-11'];
        yield 'month today' => ['month', 'today', '2026-12'];
        yield 'range today' => ['date_range', 'today', ['from' => '2026-12-02', 'to' => '2026-12-02']];
        yield 'range yesterday' => ['date_range', 'yesterday', ['from' => '2026-12-01', 'to' => '2026-12-01']];
        yield 'range previous_month' => ['date_range', 'previous_month', ['from' => '2026-11-01', 'to' => '2026-11-30']];
        yield 'range current_week' => ['date_range', 'current_week', ['from' => '2026-11-30', 'to' => '2026-12-06']];
        yield 'range previous_week' => ['date_range', 'previous_week', ['from' => '2026-11-23', 'to' => '2026-11-29']];
        yield 'range last_7_days' => ['date_range', 'last_7_days', ['from' => '2026-11-26', 'to' => '2026-12-02']];
        yield 'range last_30_days' => ['date_range', 'last_30_days', ['from' => '2026-11-03', 'to' => '2026-12-02']];
        yield 'range next_month' => ['date_range', 'next_month', ['from' => '2027-01-01', 'to' => '2027-01-31']];
    }

    #[DataProvider('relativeDefaults')]
    public function test_relative_defaults_resolve_in_the_time_zone(string $type, string $token, mixed $expected): void
    {
        $schema = InputSchema::fromArray([['key' => 'f', 'type' => $type, 'default' => $token]]);
        $now = new DateTimeImmutable('2026-12-01 23:30:00', new DateTimeZone('UTC'));

        $this->assertSame(['f' => $expected], $schema->validate([], new DateTimeZone('Europe/Rome'), $now));
    }

    public function test_relative_default_defaults_to_utc(): void
    {
        $schema = InputSchema::fromArray([['key' => 'f', 'type' => 'date', 'default' => 'today']]);
        $now = new DateTimeImmutable('2026-12-01 23:30:00', new DateTimeZone('UTC'));

        $this->assertSame(['f' => '2026-12-01'], $schema->validate([], null, $now));
    }

    public function test_a_token_is_a_literal_for_other_types_and_explicit_values_win(): void
    {
        $schema = InputSchema::fromArray([
            ['key' => 's', 'type' => 'string', 'default' => 'today'],
            ['key' => 'd', 'type' => 'date', 'default' => 'today'],
        ]);
        $now = new DateTimeImmutable('2026-06-15 10:00:00', new DateTimeZone('UTC'));

        $this->assertSame(['s' => 'today', 'd' => '2026-01-05'], $schema->validate(['d' => '2026-01-05'], null, $now));
    }

    public function test_apply_to_rewrites_only_the_subtree_at_path(): void
    {
        $schema = InputSchema::fromArray(['path' => 'data.params', 'fields' => [
            ['key' => 'month', 'type' => 'month', 'default' => 'previous_month'],
            ['key' => 'notify', 'type' => 'boolean', 'default' => false],
        ]]);
        $now = new DateTimeImmutable('2026-03-10 09:00:00', new DateTimeZone('UTC'));

        $result = $schema->applyTo(['data' => ['params' => ['notify' => 'si', 'junk' => 1], 'other' => 'kept'], 'top' => 'kept'], null, $now);

        $this->assertSame(['data' => ['params' => ['month' => '2026-02', 'notify' => true], 'other' => 'kept'], 'top' => 'kept'], $result);
        $this->assertSame(['data' => ['params' => ['month' => '2026-02', 'notify' => false]]], $schema->applyTo([], null, $now));
    }

    public function test_apply_to_without_path_replaces_the_whole_input(): void
    {
        $schema = InputSchema::fromArray([['key' => 'n', 'type' => 'integer', 'default' => 3]]);

        $this->assertSame(['n' => 3], $schema->applyTo(['other' => 'dropped']));
    }

    /**
     * @return iterable<string, array{array<mixed>, string}>
     */
    public static function invalidSchemas(): iterable
    {
        yield 'bad key' => [[['key' => 'Bad-Key', 'type' => 'string']], 'fields.0.key'];
        yield 'long key' => [[['key' => 'a'.str_repeat('b', 40), 'type' => 'string']], 'fields.0.key'];
        yield 'duplicate key' => [[['key' => 'a', 'type' => 'string'], ['key' => 'a', 'type' => 'integer']], 'fields.1.key: duplicate'];
        yield 'unknown type' => [[['key' => 'a', 'type' => 'file']], 'fields.0.type'];
        yield 'enum without options' => [[['key' => 'a', 'type' => 'enum']], 'fields.0.options'];
        yield 'enum duplicate options' => [[['key' => 'a', 'type' => 'enum', 'options' => ['x', 'x']]], 'unique'];
        yield 'ref without ref_type' => [[['key' => 'a', 'type' => 'ref']], 'fields.0.ref_type'];
        yield 'multiple on string' => [[['key' => 'a', 'type' => 'string', 'multiple' => true]], 'fields.0.multiple'];
        yield 'max_length too big' => [[['key' => 'a', 'type' => 'string', 'max_length' => 2001]], 'fields.0.max_length'];
        yield 'max_length on integer' => [[['key' => 'a', 'type' => 'integer', 'max_length' => 3]], 'fields.0.max_length'];
        yield 'min greater than max' => [[['key' => 'a', 'type' => 'integer', 'min' => 5, 'max' => 1]], 'fields.0.min'];
        yield 'min on date' => [[['key' => 'a', 'type' => 'date', 'min' => 1]], 'fields.0.min'];
        yield 'bad default' => [[['key' => 'a', 'type' => 'date', 'default' => 'someday']], 'fields.0.default'];
        yield 'bad enum default' => [[['key' => 'a', 'type' => 'enum', 'options' => ['x'], 'default' => 'y']], 'fields.0.default'];
        yield 'field not an object' => [['nope'], 'fields.0'];
        yield 'bad path' => [['path' => '../x', 'fields' => []], 'path'];
        yield 'fields not a list' => [['fields' => 'x'], 'fields'];
        yield 'required not bool' => [[['key' => 'a', 'type' => 'string', 'required' => 'yes']], 'fields.0.required'];
    }

    /**
     * @param  array<mixed>  $schema
     */
    #[DataProvider('invalidSchemas')]
    public function test_invalid_schemas_are_reported_and_refused(array $schema, string $expected): void
    {
        $errors = InputSchema::errorsFor($schema);

        $this->assertNotSame([], $errors);
        $this->assertStringContainsString($expected, implode("\n", $errors));

        $this->expectException(InvalidArgumentException::class);
        InputSchema::fromArray($schema);
    }

    public function test_at_most_thirty_fields(): void
    {
        $fields = array_map(static fn (int $i): array => ['key' => "f{$i}", 'type' => 'string'], range(1, 31));

        $this->assertStringContainsString('at most 30', implode("\n", InputSchema::errorsFor($fields)));
        $this->assertSame([], InputSchema::errorsFor(array_slice($fields, 0, 30)));
    }
}
