<?php

declare(strict_types=1);

namespace Padosoft\LaravelFlow\Input;

use DateTimeImmutable;
use DateTimeZone;
use InvalidArgumentException;
use Padosoft\LaravelFlow\Exceptions\InputSchemaViolationException;

/**
 * Declared parameters of a run: the fields a caller (a person, a chat, a
 * scheduler) must or may pass when launching a definition, with their type,
 * limits and default values.
 *
 * A definition stores its schema in `GraphDefinition::$metadata['input_schema']`
 * (the array accepted by {@see self::fromArray()}); the engine validates and
 * normalizes the run input with {@see self::applyTo()} BEFORE anything is
 * written, so an invalid launch leaves no run behind and the run only ever
 * sees normalized values. Keys of the input that the schema does not declare
 * are dropped.
 *
 * Schema shape: `{path?: string, fields: list<Field>}` or just `list<Field>`,
 * Field = `{key, type, required?, default?, label?, options?, ref_type?,
 * multiple?, min?, max?, max_length?}`. `path` ('' = the whole input) is a
 * dotted path of the input sub-tree the fields live in, e.g. `data.params`.
 *
 * Types: string, integer, number, boolean, date (`Y-m-d`), date_range
 * (`{from, to}`), month (`Y-m`), enum (one of `options`) and ref (an id of an
 * object of the host, `ref_type` names its kind; `multiple` = a list of ids).
 * Defaults of date / month / date_range fields may be a relative token (see
 * {@see self::RELATIVE_TOKENS}) resolved against "now" in the run time zone.
 *
 * Framework-free on purpose: hosts validate schemas they save with
 * {@see self::errorsFor()} and render launch forms from {@see self::fields()}.
 *
 * @api
 */
final readonly class InputSchema
{
    public const TYPE_STRING = 'string';

    public const TYPE_INTEGER = 'integer';

    public const TYPE_NUMBER = 'number';

    public const TYPE_BOOLEAN = 'boolean';

    public const TYPE_DATE = 'date';

    public const TYPE_DATE_RANGE = 'date_range';

    public const TYPE_MONTH = 'month';

    public const TYPE_ENUM = 'enum';

    public const TYPE_REF = 'ref';

    public const TYPES = [
        self::TYPE_STRING,
        self::TYPE_INTEGER,
        self::TYPE_NUMBER,
        self::TYPE_BOOLEAN,
        self::TYPE_DATE,
        self::TYPE_DATE_RANGE,
        self::TYPE_MONTH,
        self::TYPE_ENUM,
        self::TYPE_REF,
    ];

    /** Relative default values of date, month and date_range fields. */
    public const RELATIVE_TOKENS = [
        'today',
        'yesterday',
        'tomorrow',
        'current_month',
        'previous_month',
        'next_month',
        'current_week',
        'previous_week',
        'last_7_days',
        'last_30_days',
    ];

    public const MAX_FIELDS = 30;

    public const KEY_PATTERN = '/^[a-z][a-z0-9_]{0,39}$/';

    public const STRING_DEFAULT_MAX_LENGTH = 200;

    public const STRING_MAX_LENGTH = 2000;

    public const REF_MAX_LENGTH = 64;

    public const REF_DEFAULT_MAX_ITEMS = 200;

    public const REF_MAX_ITEMS = 1000;

    public const MAX_OPTIONS = 100;

    public const MAX_LABEL_LENGTH = 200;

    public const MAX_PATH_LENGTH = 200;

    private const PATH_PATTERN = '/^[A-Za-z0-9_-]+(\.[A-Za-z0-9_-]+)*$/';

    private const TRUE_STRINGS = ['1', 'true', 'si', 'sì'];

    private const FALSE_STRINGS = ['0', 'false', 'no'];

    /**
     * @param  list<array<string, mixed>>  $fields  normalized fields
     */
    private function __construct(
        private string $path,
        private array $fields,
    ) {}

    /**
     * @param  array<mixed>  $schema  `{path?, fields}` or a plain list of fields
     *
     * @throws InvalidArgumentException when the schema is not valid (see {@see self::errorsFor()})
     */
    public static function fromArray(array $schema): self
    {
        $errors = self::errorsFor($schema);

        if ($errors !== []) {
            throw new InvalidArgumentException('Invalid input schema: '.implode('; ', $errors));
        }

        [$path, $fields] = self::split($schema);
        $normalized = [];

        foreach ($fields as $field) {
            /** @var array<string, mixed> $field */
            $normalized[] = self::normalizeField($field);
        }

        return new self($path, $normalized);
    }

    public static function empty(): self
    {
        return new self('', []);
    }

    /**
     * Structural errors of a schema (empty list = valid). Meant for whoever
     * SAVES a schema (Studio, a host form) before it reaches a definition.
     *
     * @param  array<mixed>  $schema
     * @return list<string>
     */
    public static function errorsFor(array $schema): array
    {
        $errors = [];

        if (! array_is_list($schema)) {
            if (array_key_exists('path', $schema) && ! is_string($schema['path'])) {
                $errors[] = 'path: must be a string';
            }

            if (array_key_exists('fields', $schema) && (! is_array($schema['fields']) || ! array_is_list($schema['fields']))) {
                $errors[] = 'fields: must be a list';

                return $errors;
            }
        }

        [$path, $fields] = self::split($schema);

        if ($path !== '' && (strlen($path) > self::MAX_PATH_LENGTH || preg_match(self::PATH_PATTERN, $path) !== 1)) {
            $errors[] = 'path: must be a dotted path of letters, digits, "_" or "-" (max '.self::MAX_PATH_LENGTH.' characters)';
        }

        if (count($fields) > self::MAX_FIELDS) {
            $errors[] = 'fields: at most '.self::MAX_FIELDS.' fields are allowed';
        }

        $seen = [];

        foreach ($fields as $index => $field) {
            $prefix = "fields.{$index}";

            if (! is_array($field) || array_is_list($field) && $field !== []) {
                $errors[] = "{$prefix}: must be an object";

                continue;
            }

            $fieldErrors = self::fieldErrors($field, $prefix);

            if (isset($field['key']) && is_string($field['key'])) {
                if (isset($seen[$field['key']])) {
                    $fieldErrors[] = "{$prefix}.key: duplicate key";
                }

                $seen[$field['key']] = true;
            }

            if ($fieldErrors === [] && array_key_exists('default', $field) && $field['default'] !== null) {
                /** @var array<string, mixed> $field */
                $normalized = self::normalizeField($field);
                $reference = new DateTimeImmutable('2000-01-15 12:00:00', new DateTimeZone('UTC'));
                $default = self::resolveDefault($normalized, $field['default'], $reference);

                if (self::isBlank($default) || self::normalizeValue($normalized, $default)[1] !== null) {
                    $fieldErrors[] = "{$prefix}.default: does not match the field type and limits";
                }
            }

            array_push($errors, ...$fieldErrors);
        }

        return $errors;
    }

    public function isEmpty(): bool
    {
        return $this->fields === [];
    }

    /**
     * The normalized fields: always `key`, `type`, `required`, `multiple`,
     * `label` (string|null) and `default` (null = none); `options` for enum,
     * `ref_type` for ref, `max_length` for string (effective, default 200),
     * `min` / `max` when declared.
     *
     * @return list<array<string, mixed>>
     */
    public function fields(): array
    {
        return $this->fields;
    }

    public function path(): string
    {
        return $this->path;
    }

    /**
     * @return array{path: string, fields: list<array<string, mixed>>}
     */
    public function toArray(): array
    {
        return ['path' => $this->path, 'fields' => $this->fields];
    }

    /**
     * Validate and normalize the given values: one entry per declared field
     * (in declaration order), keys not declared are dropped. A missing, null
     * or empty value takes the field default, else it is an error when the
     * field is required, else null.
     *
     * @param  array<mixed>  $values
     * @param  DateTimeZone|null  $tz  time zone of relative defaults (default UTC)
     * @param  DateTimeImmutable|null  $now  reference instant of relative defaults (default now)
     * @return array<string, mixed>
     *
     * @throws InputSchemaViolationException
     */
    public function validate(array $values, ?DateTimeZone $tz = null, ?DateTimeImmutable $now = null): array
    {
        $tz ??= new DateTimeZone('UTC');
        $reference = ($now ?? new DateTimeImmutable('now', $tz))->setTimezone($tz);
        $normalized = [];
        $errors = [];

        foreach ($this->fields as $field) {
            /** @var string $key */
            $key = $field['key'];
            $raw = array_key_exists($key, $values) ? $values[$key] : null;

            if (self::isBlank($raw)) {
                if ($field['default'] === null) {
                    if ($field['required'] === true) {
                        $errors[$key] = InputSchemaViolationException::REQUIRED;
                    } else {
                        $normalized[$key] = null;
                    }

                    continue;
                }

                $raw = self::resolveDefault($field, $field['default'], $reference);
            }

            [$value, $error] = self::normalizeValue($field, $raw);

            if ($error !== null) {
                $errors[$key] = $error;

                continue;
            }

            $normalized[$key] = $value;
        }

        if ($errors !== []) {
            throw new InputSchemaViolationException($errors);
        }

        return $normalized;
    }

    /**
     * Validate the input sub-tree at {@see self::path()} and write it back
     * normalized (the rest of the input is left as is). An empty schema
     * returns the input unchanged.
     *
     * @param  array<mixed>  $input
     * @return array<mixed>
     *
     * @throws InputSchemaViolationException
     */
    public function applyTo(array $input, ?DateTimeZone $tz = null, ?DateTimeImmutable $now = null): array
    {
        if ($this->isEmpty()) {
            return $input;
        }

        if ($this->path === '') {
            return $this->validate($input, $tz, $now);
        }

        $segments = explode('.', $this->path);
        $subtree = $input;

        foreach ($segments as $segment) {
            $subtree = is_array($subtree) && array_key_exists($segment, $subtree) ? $subtree[$segment] : null;
        }

        return self::writeAt($input, $segments, $this->validate(is_array($subtree) ? $subtree : [], $tz, $now));
    }

    /**
     * @param  array<mixed>  $schema
     * @return array{0: string, 1: array<mixed>}
     */
    private static function split(array $schema): array
    {
        if (array_is_list($schema)) {
            return ['', $schema];
        }

        $path = is_string($schema['path'] ?? null) ? trim($schema['path']) : '';
        $fields = is_array($schema['fields'] ?? null) ? $schema['fields'] : [];

        return [$path, $fields];
    }

    /**
     * @param  array<mixed>  $field
     * @return list<string>
     */
    private static function fieldErrors(array $field, string $prefix): array
    {
        $errors = [];
        $key = $field['key'] ?? null;
        $type = $field['type'] ?? null;

        if (! is_string($key) || preg_match(self::KEY_PATTERN, $key) !== 1) {
            $errors[] = "{$prefix}.key: must match ^[a-z][a-z0-9_]{0,39}$";
        }

        if (! is_string($type) || ! in_array($type, self::TYPES, true)) {
            $errors[] = "{$prefix}.type: must be one of ".implode(', ', self::TYPES);

            return $errors;
        }

        foreach (['required', 'multiple'] as $flag) {
            if (isset($field[$flag]) && ! is_bool($field[$flag])) {
                $errors[] = "{$prefix}.{$flag}: must be a boolean";
            }
        }

        if (($field['multiple'] ?? false) === true && $type !== self::TYPE_REF) {
            $errors[] = "{$prefix}.multiple: only ref fields may be multiple";
        }

        if (isset($field['label']) && (! is_string($field['label']) || self::length($field['label']) > self::MAX_LABEL_LENGTH)) {
            $errors[] = "{$prefix}.label: must be a string of at most ".self::MAX_LABEL_LENGTH.' characters';
        }

        if ($type === self::TYPE_ENUM) {
            $options = $field['options'] ?? null;

            if (! is_array($options) || ! array_is_list($options) || $options === [] || count($options) > self::MAX_OPTIONS) {
                $errors[] = "{$prefix}.options: an enum needs a list of 1 to ".self::MAX_OPTIONS.' options';
            } else {
                foreach ($options as $option) {
                    if (! is_string($option) || trim($option) === '' || self::length($option) > self::MAX_LABEL_LENGTH) {
                        $errors[] = "{$prefix}.options: every option must be a non-empty string of at most ".self::MAX_LABEL_LENGTH.' characters';

                        break;
                    }
                }

                if (count(array_unique(array_map(static fn (mixed $o): string => is_string($o) ? trim($o) : '', $options))) !== count($options)) {
                    $errors[] = "{$prefix}.options: options must be unique";
                }
            }
        } elseif (isset($field['options'])) {
            $errors[] = "{$prefix}.options: only enum fields have options";
        }

        if ($type === self::TYPE_REF) {
            $refType = $field['ref_type'] ?? null;

            if (! is_string($refType) || trim($refType) === '' || self::length($refType) > self::REF_MAX_LENGTH) {
                $errors[] = "{$prefix}.ref_type: a ref needs a non-empty ref_type of at most ".self::REF_MAX_LENGTH.' characters';
            }
        }

        $min = $field['min'] ?? null;
        $max = $field['max'] ?? null;
        $multipleRef = $type === self::TYPE_REF && ($field['multiple'] ?? false) === true;

        foreach (['min' => $min, 'max' => $max] as $name => $bound) {
            if ($bound === null) {
                continue;
            }

            if (in_array($type, [self::TYPE_INTEGER, self::TYPE_NUMBER], true)) {
                if (! is_int($bound) && ! (is_float($bound) && is_finite($bound))) {
                    $errors[] = "{$prefix}.{$name}: must be a number";
                }

                continue;
            }

            if ($type === self::TYPE_STRING || $multipleRef) {
                $ceiling = $type === self::TYPE_STRING ? self::STRING_MAX_LENGTH : self::REF_MAX_ITEMS;

                if (! is_int($bound) || $bound < 0 || $bound > $ceiling) {
                    $errors[] = "{$prefix}.{$name}: must be an integer between 0 and {$ceiling}";
                }

                continue;
            }

            $errors[] = "{$prefix}.{$name}: not supported for type {$type}";
        }

        if ((is_int($min) || is_float($min)) && (is_int($max) || is_float($max)) && $min > $max) {
            $errors[] = "{$prefix}.min: must not be greater than max";
        }

        if (isset($field['max_length'])) {
            $maxLength = $field['max_length'];

            if ($type !== self::TYPE_STRING) {
                $errors[] = "{$prefix}.max_length: only string fields have max_length";
            } elseif (! is_int($maxLength) || $maxLength < 1 || $maxLength > self::STRING_MAX_LENGTH) {
                $errors[] = "{$prefix}.max_length: must be an integer between 1 and ".self::STRING_MAX_LENGTH;
            }
        }

        return $errors;
    }

    /**
     * @param  array<string, mixed>  $field  a field that passed {@see self::fieldErrors()}
     * @return array<string, mixed>
     */
    private static function normalizeField(array $field): array
    {
        /** @var string $type */
        $type = $field['type'];
        $normalized = [
            'key' => $field['key'],
            'type' => $type,
            'required' => ($field['required'] ?? false) === true,
            'multiple' => ($field['multiple'] ?? false) === true,
            'label' => isset($field['label']) && is_string($field['label']) ? $field['label'] : null,
            'default' => $field['default'] ?? null,
        ];

        if ($type === self::TYPE_ENUM && is_array($field['options'] ?? null)) {
            $normalized['options'] = array_values(array_map(static fn (mixed $o): string => is_string($o) ? trim($o) : '', $field['options']));
        }

        if ($type === self::TYPE_REF && is_string($field['ref_type'] ?? null)) {
            $normalized['ref_type'] = trim($field['ref_type']);
        }

        if ($type === self::TYPE_STRING) {
            $normalized['max_length'] = is_int($field['max_length'] ?? null) ? $field['max_length'] : self::STRING_DEFAULT_MAX_LENGTH;
        }

        foreach (['min', 'max'] as $bound) {
            if (isset($field[$bound]) && (is_int($field[$bound]) || is_float($field[$bound]))) {
                $normalized[$bound] = $field[$bound];
            }
        }

        return $normalized;
    }

    private static function isBlank(mixed $value): bool
    {
        return $value === null
            || (is_string($value) && trim($value) === '')
            || $value === [];
    }

    /**
     * @param  array<string, mixed>  $field
     */
    private static function resolveDefault(array $field, mixed $default, DateTimeImmutable $reference): mixed
    {
        if (! is_string($default)
            || ! in_array($default, self::RELATIVE_TOKENS, true)
            || ! in_array($field['type'], [self::TYPE_DATE, self::TYPE_MONTH, self::TYPE_DATE_RANGE], true)) {
            return $default;
        }

        [$from, $to] = self::tokenRange($default, $reference);

        return match ($field['type']) {
            self::TYPE_DATE => $from->format('Y-m-d'),
            self::TYPE_MONTH => $from->format('Y-m'),
            default => ['from' => $from->format('Y-m-d'), 'to' => $to->format('Y-m-d')],
        };
    }

    /**
     * @return array{0: DateTimeImmutable, 1: DateTimeImmutable}
     */
    private static function tokenRange(string $token, DateTimeImmutable $reference): array
    {
        $today = $reference->setTime(0, 0);
        $monday = $today->modify('-'.((int) $today->format('N') - 1).' days');

        return match ($token) {
            'yesterday' => [$today->modify('-1 day'), $today->modify('-1 day')],
            'tomorrow' => [$today->modify('+1 day'), $today->modify('+1 day')],
            'current_month' => [$today->modify('first day of this month'), $today->modify('last day of this month')],
            'previous_month' => [$today->modify('first day of previous month'), $today->modify('last day of previous month')],
            'next_month' => [$today->modify('first day of next month'), $today->modify('last day of next month')],
            'current_week' => [$monday, $monday->modify('+6 days')],
            'previous_week' => [$monday->modify('-7 days'), $monday->modify('-1 day')],
            'last_7_days' => [$today->modify('-6 days'), $today],
            'last_30_days' => [$today->modify('-29 days'), $today],
            default => [$today, $today],
        };
    }

    /**
     * @param  array<string, mixed>  $field
     * @return array{0: mixed, 1: string|null} normalized value, error code
     */
    private static function normalizeValue(array $field, mixed $raw): array
    {
        $min = $field['min'] ?? null;
        $max = $field['max'] ?? null;

        switch ($field['type']) {
            case self::TYPE_STRING:
                if (is_int($raw) || is_float($raw)) {
                    $raw = (string) $raw;
                }

                if (! is_string($raw)) {
                    return [null, InputSchemaViolationException::TYPE];
                }

                $value = trim($raw);
                $length = self::length($value);

                if ($length > (is_int($field['max_length'] ?? null) ? $field['max_length'] : self::STRING_DEFAULT_MAX_LENGTH)) {
                    return [null, InputSchemaViolationException::MAX_LENGTH];
                }

                return [$value, self::boundError($length, $min, $max)];

            case self::TYPE_INTEGER:
                $value = match (true) {
                    is_int($raw) => $raw,
                    is_float($raw) && is_finite($raw) && floor($raw) === $raw && abs($raw) < 1e15 => (int) $raw,
                    is_string($raw) && preg_match('/^[+-]?\d{1,15}$/', trim($raw)) === 1 => (int) trim($raw),
                    default => null,
                };

                return $value === null ? [null, InputSchemaViolationException::TYPE] : [$value, self::boundError($value, $min, $max)];

            case self::TYPE_NUMBER:
                $value = match (true) {
                    is_int($raw), is_float($raw) && is_finite($raw) => $raw,
                    is_string($raw) && preg_match('/^[+-]?\d{1,15}$/', trim($raw)) === 1 => (int) trim($raw),
                    is_string($raw) && is_numeric(trim($raw)) => (float) trim($raw),
                    default => null,
                };

                if ($value === null || (is_float($value) && ! is_finite($value))) {
                    return [null, InputSchemaViolationException::TYPE];
                }

                return [$value, self::boundError($value, $min, $max)];

            case self::TYPE_BOOLEAN:
                if (is_bool($raw)) {
                    return [$raw, null];
                }

                if ($raw === 1 || $raw === 0) {
                    return [$raw === 1, null];
                }

                if (is_string($raw)) {
                    $lower = mb_strtolower(trim($raw), 'UTF-8');

                    if (in_array($lower, self::TRUE_STRINGS, true)) {
                        return [true, null];
                    }

                    if (in_array($lower, self::FALSE_STRINGS, true)) {
                        return [false, null];
                    }
                }

                return [null, InputSchemaViolationException::TYPE];

            case self::TYPE_DATE:
                if (! is_string($raw)) {
                    return [null, InputSchemaViolationException::TYPE];
                }

                $date = self::date(trim($raw));

                return $date === null ? [null, InputSchemaViolationException::FORMAT] : [$date, null];

            case self::TYPE_MONTH:
                if (! is_string($raw)) {
                    return [null, InputSchemaViolationException::TYPE];
                }

                $value = trim($raw);

                return preg_match('/^\d{4}-(0[1-9]|1[0-2])$/', $value) === 1 ? [$value, null] : [null, InputSchemaViolationException::FORMAT];

            case self::TYPE_DATE_RANGE:
                if (! is_array($raw)) {
                    return [null, InputSchemaViolationException::TYPE];
                }

                $from = is_string($raw['from'] ?? null) ? self::date(trim($raw['from'])) : null;
                $to = is_string($raw['to'] ?? null) ? self::date(trim($raw['to'])) : null;

                if ($from === null || $to === null) {
                    return [null, InputSchemaViolationException::FORMAT];
                }

                return $from > $to ? [null, InputSchemaViolationException::RANGE] : [['from' => $from, 'to' => $to], null];

            case self::TYPE_ENUM:
                if (is_int($raw) || is_float($raw)) {
                    $raw = (string) $raw;
                }

                if (! is_string($raw)) {
                    return [null, InputSchemaViolationException::TYPE];
                }

                $value = trim($raw);
                $options = is_array($field['options'] ?? null) ? $field['options'] : [];

                return in_array($value, $options, true) ? [$value, null] : [null, InputSchemaViolationException::ENUM];

            case self::TYPE_REF:
                if (($field['multiple'] ?? false) !== true) {
                    return self::ref($raw);
                }

                if (! is_array($raw) || ! array_is_list($raw)) {
                    return [null, InputSchemaViolationException::TYPE];
                }

                $ids = [];

                foreach ($raw as $item) {
                    [$id, $error] = self::ref($item);

                    if ($error !== null) {
                        return [null, $error];
                    }

                    /** @var int|string $id */
                    $ids[get_debug_type($id).':'.$id] = $id;
                }

                $ids = array_values($ids);
                $count = count($ids);

                if (is_int($min) && $count < $min) {
                    return [null, InputSchemaViolationException::MIN];
                }

                if ($count > (is_int($max) ? $max : self::REF_DEFAULT_MAX_ITEMS)) {
                    return [null, InputSchemaViolationException::MAX];
                }

                return [$ids, null];
        }

        return [null, InputSchemaViolationException::TYPE];
    }

    /**
     * @return array{0: int|string|null, 1: string|null}
     */
    private static function ref(mixed $raw): array
    {
        if (is_int($raw)) {
            return $raw > 0 ? [$raw, null] : [null, InputSchemaViolationException::TYPE];
        }

        if (! is_string($raw) || trim($raw) === '') {
            return [null, InputSchemaViolationException::TYPE];
        }

        $value = trim($raw);

        return self::length($value) > self::REF_MAX_LENGTH ? [null, InputSchemaViolationException::MAX_LENGTH] : [$value, null];
    }

    private static function boundError(int|float $value, mixed $min, mixed $max): ?string
    {
        if ((is_int($min) || is_float($min)) && $value < $min) {
            return InputSchemaViolationException::MIN;
        }

        if ((is_int($max) || is_float($max)) && $value > $max) {
            return InputSchemaViolationException::MAX;
        }

        return null;
    }

    private static function date(string $value): ?string
    {
        if (preg_match('/^\d{4}-\d{2}-\d{2}$/', $value) !== 1) {
            return null;
        }

        $date = DateTimeImmutable::createFromFormat('!Y-m-d', $value, new DateTimeZone('UTC'));

        return $date !== false && $date->format('Y-m-d') === $value ? $value : null;
    }

    private static function length(string $value): int
    {
        return mb_strlen($value, 'UTF-8');
    }

    /**
     * @param  array<mixed>  $input
     * @param  list<string>  $segments
     * @param  array<mixed>  $value
     * @return array<mixed>
     */
    private static function writeAt(array $input, array $segments, array $value): array
    {
        $segment = array_shift($segments);

        if ($segment === null) {
            return $value;
        }

        $child = isset($input[$segment]) && is_array($input[$segment]) ? $input[$segment] : [];
        $input[$segment] = $segments === [] ? $value : self::writeAt($child, $segments, $value);

        return $input;
    }
}
