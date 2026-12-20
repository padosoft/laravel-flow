<?php

declare(strict_types=1);

namespace Padosoft\LaravelFlow\Tests\Unit\Executor\Nodes;

use Padosoft\LaravelFlow\Executor\GraphRunResult;
use Padosoft\LaravelFlow\Executor\Nodes\RespondNode;
use Padosoft\LaravelFlow\Executor\State\NodeState;
use Padosoft\LaravelFlow\Executor\State\RunState;
use Padosoft\LaravelFlow\FlowEngine;
use Padosoft\LaravelFlow\Graph\Connection;
use Padosoft\LaravelFlow\Graph\GraphDefinition;
use Padosoft\LaravelFlow\Graph\GraphNode;
use Padosoft\LaravelFlow\Graph\GraphValidator;
use Padosoft\LaravelFlow\Node\NodeContext;
use Padosoft\LaravelFlow\Node\NodeRegistry;
use Padosoft\LaravelFlow\Node\ProducesRunResponse;
use Padosoft\LaravelFlow\Tests\Fixtures\GraphNodes\FailingGraphNode;
use Padosoft\LaravelFlow\Tests\Fixtures\GraphNodes\JsonEmitNode;
use Padosoft\LaravelFlow\Tests\Fixtures\GraphNodes\PassThroughNode;
use Padosoft\LaravelFlow\Tests\TestCase;

final class RespondNodeTest extends TestCase
{
    protected function defineEnvironment($app): void
    {
        $app['config']->set('laravel-flow.nodes.handlers', [PassThroughNode::class, JsonEmitNode::class, FailingGraphNode::class]);
    }

    /**
     * @param  array<string, mixed>  $inputs
     * @return array<string, mixed>
     */
    private static function respond(array $inputs, bool $dryRun = false): array
    {
        $result = (new RespondNode)->execute(new NodeContext('run-1', 'demo', 'respond', $inputs, dryRun: $dryRun));

        self::assertTrue($result->success);
        self::assertFalse($result->dryRunSkipped);
        /** @var array<string, mixed> $response */
        $response = $result->outputs['response'];

        return $response;
    }

    public function test_registered_as_builtin_with_its_ports(): void
    {
        $registry = $this->app->make(NodeRegistry::class);
        $definition = $registry->get('flow.respond');

        $this->assertSame(RespondNode::class, $definition->handlerClass);
        $this->assertSame('flow', $definition->category);
        $this->assertSame('Respond', $definition->name);
        $this->assertTrue(is_subclass_of(RespondNode::class, ProducesRunResponse::class));
        $this->assertSame(['in', 'text', 'columns', 'rows', 'attachments'], array_map(static fn ($p) => $p->key, $definition->inputs));
        $this->assertSame(['response'], array_map(static fn ($p) => $p->key, $definition->outputs));

        foreach ($definition->inputs as $port) {
            $this->assertFalse($port->required, $port->key);
        }
    }

    public function test_empty_inputs_give_an_empty_response(): void
    {
        $this->assertSame(['text' => null, 'columns' => [], 'rows' => [], 'attachments' => []], self::respond([]));
    }

    public function test_text_as_string_or_as_testo_text_array(): void
    {
        $this->assertSame('Fatto.', self::respond(['text' => '  Fatto.  '])['text']);
        $this->assertSame('Ciao', self::respond(['text' => ['testo' => 'Ciao', 'altro' => 1]])['text']);
        $this->assertSame('Hello', self::respond(['text' => ['text' => 'Hello']])['text']);
        $this->assertSame('12', self::respond(['text' => 12])['text']);
        $this->assertNull(self::respond(['text' => ['nothing' => 'here']])['text']);
        $this->assertNull(self::respond(['text' => '   '])['text']);
    }

    public function test_text_is_cut_at_4000_multibyte_characters(): void
    {
        $text = self::respond(['text' => str_repeat('è', 4100)])['text'];

        $this->assertIsString($text);
        $this->assertSame(4000, mb_strlen($text, 'UTF-8'));
        $this->assertTrue(mb_check_encoding($text, 'UTF-8'));
    }

    public function test_table_is_cut_to_its_limits_and_keeps_only_column_keys(): void
    {
        $columns = array_map(static fn (int $i): array => ['key' => "c{$i}", 'label' => "Col {$i}"], range(1, 10));
        $columns[] = ['label' => 'no key'];
        $rows = array_map(static fn (int $i): array => ['c1' => str_repeat('x', 300), 'c2' => $i, 'c3' => ['nested'], 'secret' => 'drop'], range(1, 60));

        $response = self::respond(['columns' => $columns, 'rows' => $rows]);

        $this->assertCount(8, $response['columns']);
        $this->assertSame(['key' => 'c1', 'label' => 'Col 1'], $response['columns'][0]);
        $this->assertCount(50, $response['rows']);
        $first = $response['rows'][0];
        $this->assertSame(['c1', 'c2', 'c3', 'c4', 'c5', 'c6', 'c7', 'c8'], array_keys($first));
        $this->assertSame(200, mb_strlen((string) $first['c1']));
        $this->assertSame(1, $first['c2']);
        $this->assertNull($first['c3']);
        $this->assertNull($first['c4']);
    }

    public function test_columns_default_to_the_first_row_keys(): void
    {
        $response = self::respond(['rows' => [['name' => 'Ada', 'hours' => 8.5], ['name' => 'Bob', 'hours' => 7]]]);

        $this->assertSame([['key' => 'name', 'label' => 'name'], ['key' => 'hours', 'label' => 'hours']], $response['columns']);
        $this->assertSame([['name' => 'Ada', 'hours' => 8.5], ['name' => 'Bob', 'hours' => 7]], $response['rows']);
    }

    public function test_attachments_are_limited_and_unsafe_urls_dropped(): void
    {
        $attachments = [
            ['name' => 'report.pdf', 'url' => 'https://files.example.test/r.pdf', 'mime' => 'application/pdf', 'size' => 1024, 'expires_at' => '2026-12-31T00:00:00Z', 'ref' => 'doc:1', 'evil' => 'x'],
            ['name' => 'local', 'url' => '/downloads/1'],
            ['name' => 'js', 'url' => 'javascript:alert(1)'],
            ['name' => 'proto-relative', 'url' => '//evil.test/x'],
            ['url' => 'https://no-name.test'],
            ['name' => 'negative', 'size' => -1],
        ];

        for ($i = 0; $i < 12; $i++) {
            $attachments[] = ['name' => "extra-{$i}"];
        }

        $response = self::respond(['attachments' => $attachments]);

        $this->assertCount(10, $response['attachments']);
        $this->assertSame(['name' => 'report.pdf', 'url' => 'https://files.example.test/r.pdf', 'ref' => 'doc:1', 'mime' => 'application/pdf', 'expires_at' => '2026-12-31T00:00:00Z', 'size' => 1024], $response['attachments'][0]);
        $this->assertSame(['name' => 'local', 'url' => '/downloads/1'], $response['attachments'][1]);
        $this->assertSame(['name' => 'js'], $response['attachments'][2]);
        $this->assertSame(['name' => 'proto-relative'], $response['attachments'][3]);
        $this->assertSame(['name' => 'negative'], $response['attachments'][4]);
    }

    public function test_runs_the_same_in_a_dry_run(): void
    {
        $this->assertSame(self::respond(['text' => 'x']), self::respond(['text' => 'x'], dryRun: true));
    }

    public function test_graph_result_carries_the_response_of_the_last_succeeded_respond_node(): void
    {
        $graph = new GraphDefinition([
            new GraphNode('src', 'test.jsonemit'),
            new GraphNode('first', 'flow.respond', ['text' => 'first']),
            new GraphNode('last', 'flow.respond'),
        ], [
            new Connection('src', 'data', 'first', 'in'),
            new Connection('first', 'response', 'last', 'in'),
            new Connection('src', 'data', 'last', 'rows'),
        ]);
        $this->app->make(GraphValidator::class)->validate($graph);

        foreach ([false, true] as $dryRun) {
            $engine = $this->app->make(FlowEngine::class);
            $result = $dryRun ? $engine->dryRunGraph($graph, []) : $engine->runGraph($graph, []);

            $this->assertSame(RunState::Succeeded, $result->state);
            $this->assertSame(['src' => 'test.jsonemit', 'first' => 'flow.respond', 'last' => 'flow.respond'], $result->nodeTypes);
            $this->assertIsArray($result->response);
            $this->assertNull($result->response['text']);
            $this->assertSame($result->nodeOutputs['last']['response'], $result->response);
        }
    }

    public function test_response_is_null_without_a_respond_node_or_when_it_did_not_succeed(): void
    {
        $engine = $this->app->make(FlowEngine::class);

        $plain = $engine->runGraph(new GraphDefinition([new GraphNode('a', 'test.pass', ['in' => ['v' => 1]])], []), []);
        $this->assertNull($plain->response);

        $blocked = $engine->runGraph(new GraphDefinition([
            new GraphNode('boom', 'test.fail'),
            new GraphNode('answer', 'flow.respond', ['text' => 'never']),
        ], [new Connection('boom', 'out', 'answer', 'in')]), []);
        $this->assertSame(NodeState::Blocked, $blocked->nodeStates['answer']);
        $this->assertNull($blocked->response);
    }

    public function test_effects_lists_every_reached_node_in_topological_order(): void
    {
        $result = new GraphRunResult(
            'run',
            RunState::Failed,
            ['b' => NodeState::Blocked, 'a' => NodeState::Failed, 'z' => NodeState::Succeeded],
            ['z' => ['out' => 1]],
            ['a' => 'boom'],
            [],
            ['a' => 'test.fail', 'b' => 'flow.respond', 'never' => 'test.pass'],
        );

        $this->assertSame([
            ['node_id' => 'a', 'type' => 'test.fail', 'state' => 'failed', 'outputs' => [], 'error' => 'boom'],
            ['node_id' => 'b', 'type' => 'flow.respond', 'state' => 'blocked', 'outputs' => [], 'error' => null],
            ['node_id' => 'z', 'type' => null, 'state' => 'succeeded', 'outputs' => ['out' => 1], 'error' => null],
        ], $result->effects());
    }
}
