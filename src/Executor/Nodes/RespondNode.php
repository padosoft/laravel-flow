<?php

declare(strict_types=1);

namespace Padosoft\LaravelFlow\Executor\Nodes;

use Padosoft\LaravelFlow\Node\Attributes\FlowNode;
use Padosoft\LaravelFlow\Node\Attributes\Input;
use Padosoft\LaravelFlow\Node\Attributes\Output;
use Padosoft\LaravelFlow\Node\FlowNodeHandler;
use Padosoft\LaravelFlow\Node\NodeContext;
use Padosoft\LaravelFlow\Node\NodeResult;
use Padosoft\LaravelFlow\Node\PortType;
use Padosoft\LaravelFlow\Node\ProducesRunResponse;

/**
 * Built-in `flow.respond`: the answer of a run to whoever launched it — a
 * text, an optional small table and optional attachments — emitted on the
 * `response` output (see {@see ProducesRunResponse}).
 *
 * Inputs (all optional): `in` (any value, only to order the node after its
 * upstream), `text` (a string, or an array with a `testo` / `text` string —
 * so a text-writing node's whole output can be wired in directly), `columns`
 * (`list<{key, label}>`), `rows` (`list<array<string, scalar|null>>`; only the
 * column keys are kept — with no columns they are taken from the first row)
 * and `attachments` (`list<{name, url?, ref?, mime?, size?, expires_at?}>`;
 * a url must be http(s) or a site-relative path).
 *
 * Output `response` = `{text: string|null, columns: list, rows: list,
 * attachments: list}`, cut to the limits below (multibyte-safe). Pure, no
 * side effect: it runs the same in a dry run.
 *
 * @api
 */
#[FlowNode(type: 'flow.respond', category: 'flow', name: 'Respond', description: 'Answer of the run to whoever launched it: text, a small table, attachments.')]
final class RespondNode implements FlowNodeHandler, ProducesRunResponse
{
    public const MAX_TEXT_LENGTH = 4000;

    public const MAX_COLUMNS = 8;

    public const MAX_ROWS = 50;

    public const MAX_CELL_LENGTH = 200;

    public const MAX_ATTACHMENTS = 10;

    private const MAX_LABEL_LENGTH = 200;

    private const MAX_URL_LENGTH = 2000;

    #[Input(type: PortType::Any, required: false)]
    public mixed $in = null;

    #[Input(type: PortType::Any, required: false)]
    public mixed $text = null;

    /** @var list<array{key: string, label: string}> */
    #[Input(type: PortType::Json, required: false)]
    public array $columns = [];

    /** @var list<array<string, scalar|null>> */
    #[Input(type: PortType::Json, required: false)]
    public array $rows = [];

    /** @var list<array<string, mixed>> */
    #[Input(type: PortType::Json, required: false)]
    public array $attachments = [];

    /** @var array{text: string|null, columns: list<array{key: string, label: string}>, rows: list<array<string, scalar|null>>, attachments: list<array<string, mixed>>} */
    #[Output(type: PortType::Json)]
    public array $response;

    public function execute(NodeContext $context): NodeResult
    {
        $rows = is_array($context->inputs['rows'] ?? null) ? $context->inputs['rows'] : [];
        $columns = self::columns(is_array($context->inputs['columns'] ?? null) ? $context->inputs['columns'] : [], $rows);

        return NodeResult::success(['response' => [
            'text' => self::text($context->inputs['text'] ?? null),
            'columns' => $columns,
            'rows' => self::rows($rows, $columns),
            'attachments' => self::attachments(is_array($context->inputs['attachments'] ?? null) ? $context->inputs['attachments'] : []),
        ]]);
    }

    private static function text(mixed $value): ?string
    {
        if (is_array($value)) {
            $value = $value['testo'] ?? $value['text'] ?? null;
        }

        if (is_int($value) || is_float($value)) {
            $value = (string) $value;
        }

        if (! is_string($value) || trim($value) === '') {
            return null;
        }

        return self::cut(trim($value), self::MAX_TEXT_LENGTH);
    }

    /**
     * @param  array<mixed>  $columns
     * @param  array<mixed>  $rows
     * @return list<array{key: string, label: string}>
     */
    private static function columns(array $columns, array $rows): array
    {
        $normalized = [];

        foreach ($columns as $column) {
            if (! is_array($column) || ! is_string($column['key'] ?? null) || trim($column['key']) === '') {
                continue;
            }

            $key = self::cut(trim($column['key']), self::MAX_LABEL_LENGTH);
            $label = is_string($column['label'] ?? null) && trim($column['label']) !== '' ? self::cut(trim($column['label']), self::MAX_LABEL_LENGTH) : $key;
            $normalized[$key] = ['key' => $key, 'label' => $label];
        }

        if ($normalized === []) {
            $first = array_values($rows)[0] ?? null;

            foreach (is_array($first) ? array_keys($first) : [] as $key) {
                if (is_string($key) && trim($key) !== '') {
                    $key = self::cut(trim($key), self::MAX_LABEL_LENGTH);
                    $normalized[$key] = ['key' => $key, 'label' => $key];
                }
            }
        }

        return array_slice(array_values($normalized), 0, self::MAX_COLUMNS);
    }

    /**
     * @param  array<mixed>  $rows
     * @param  list<array{key: string, label: string}>  $columns
     * @return list<array<string, scalar|null>>
     */
    private static function rows(array $rows, array $columns): array
    {
        if ($columns === []) {
            return [];
        }

        $normalized = [];

        foreach ($rows as $row) {
            if (! is_array($row)) {
                continue;
            }

            $cells = [];

            foreach ($columns as $column) {
                $cells[$column['key']] = self::cell($row[$column['key']] ?? null);
            }

            $normalized[] = $cells;

            if (count($normalized) >= self::MAX_ROWS) {
                break;
            }
        }

        return $normalized;
    }

    private static function cell(mixed $value): string|int|float|bool|null
    {
        if (is_string($value)) {
            return self::cut($value, self::MAX_CELL_LENGTH);
        }

        if (is_int($value) || is_bool($value) || (is_float($value) && is_finite($value))) {
            return $value;
        }

        return null;
    }

    /**
     * @param  array<mixed>  $attachments
     * @return list<array<string, mixed>>
     */
    private static function attachments(array $attachments): array
    {
        $normalized = [];

        foreach ($attachments as $attachment) {
            if (! is_array($attachment) || ! is_string($attachment['name'] ?? null) || trim($attachment['name']) === '') {
                continue;
            }

            $item = ['name' => self::cut(trim($attachment['name']), self::MAX_LABEL_LENGTH)];
            $url = $attachment['url'] ?? null;

            if (is_string($url) && self::safeUrl(trim($url))) {
                $item['url'] = trim($url);
            }

            foreach (['ref' => self::MAX_LABEL_LENGTH, 'mime' => 100, 'expires_at' => 64] as $key => $max) {
                if (is_string($attachment[$key] ?? null) && trim($attachment[$key]) !== '') {
                    $item[$key] = self::cut(trim($attachment[$key]), $max);
                }
            }

            if (is_int($attachment['size'] ?? null) && $attachment['size'] >= 0) {
                $item['size'] = $attachment['size'];
            }

            $normalized[] = $item;

            if (count($normalized) >= self::MAX_ATTACHMENTS) {
                break;
            }
        }

        return $normalized;
    }

    private static function safeUrl(string $url): bool
    {
        if ($url === '' || strlen($url) > self::MAX_URL_LENGTH || preg_match('/[\s\x00-\x1F]/', $url) === 1) {
            return false;
        }

        if (str_starts_with($url, '/')) {
            return ! str_starts_with($url, '//');
        }

        return preg_match('#^https?://[^/]#i', $url) === 1 && filter_var($url, FILTER_VALIDATE_URL) !== false;
    }

    private static function cut(string $value, int $max): string
    {
        return mb_strlen($value, 'UTF-8') > $max ? mb_substr($value, 0, $max, 'UTF-8') : $value;
    }
}
