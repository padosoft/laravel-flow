<?php

declare(strict_types=1);

namespace Padosoft\LaravelFlow\Tests\Unit\Persistence;

use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Sleep;
use Padosoft\LaravelFlow\Contracts\AuditRepository;
use Padosoft\LaravelFlow\Contracts\DefinitionRepository;
use Padosoft\LaravelFlow\Contracts\FlowStore;
use Padosoft\LaravelFlow\Contracts\RunNodeRepository;
use Padosoft\LaravelFlow\Contracts\RunRepository;
use Padosoft\LaravelFlow\Exceptions\FlowExecutionException;
use Padosoft\LaravelFlow\Exceptions\InputSchemaViolationException;
use Padosoft\LaravelFlow\Executor\Jobs\CoordinatorJob;
use Padosoft\LaravelFlow\Executor\State\RunState;
use Padosoft\LaravelFlow\FlowEngine;
use Padosoft\LaravelFlow\FlowExecutionOptions;
use Padosoft\LaravelFlow\Graph\Connection;
use Padosoft\LaravelFlow\Graph\Exceptions\InvalidGraphException;
use Padosoft\LaravelFlow\Graph\GraphDefinition;
use Padosoft\LaravelFlow\Graph\GraphNode;
use Padosoft\LaravelFlow\Models\FlowRunRecord;
use Padosoft\LaravelFlow\Tests\Fixtures\GraphNodes\ContextProbeNode;
use Padosoft\LaravelFlow\Tests\Fixtures\GraphNodes\PassThroughNode;

/**
 * Launching persisted definitions on request: declared input schema checked
 * before anything is written, idempotent dispatch, dry-run preview, the run
 * response and waiting for a short run.
 */
final class RunLaunchTest extends PersistenceTestCase
{
    private const SCHEMA = [
        'fields' => [
            ['key' => 'month', 'type' => 'month', 'required' => true, 'default' => 'previous_month'],
            ['key' => 'notify', 'type' => 'boolean', 'default' => false],
            ['key' => 'format', 'type' => 'enum', 'options' => ['pdf', 'xlsx'], 'required' => true],
        ],
    ];

    protected function defineEnvironment($app): void
    {
        parent::defineEnvironment($app);
        $app['config']->set('queue.default', 'sync');
        $app['config']->set('laravel-flow.persistence.enabled', true);
        $app['config']->set('laravel-flow.nodes.handlers', [PassThroughNode::class, ContextProbeNode::class]);
    }

    protected function setUp(): void
    {
        parent::setUp();
        $this->migrateFlowTables();
        ContextProbeNode::$seen = [];
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        Sleep::fake(false);

        parent::tearDown();
    }

    private function engine(): FlowEngine
    {
        return $this->app->make(FlowEngine::class);
    }

    /**
     * @param  array<string, mixed>|null  $schema
     */
    private function publish(string $name, ?array $schema = self::SCHEMA, ?GraphDefinition $graph = null): void
    {
        $graph ??= new GraphDefinition([
            new GraphNode('probe', 'test.context_probe'),
            new GraphNode('answer', 'flow.respond', ['text' => 'Report ready']),
        ], [new Connection('probe', 'out', 'answer', 'in')]);
        $metadata = $schema === null ? $graph->metadata : ['input_schema' => $schema] + $graph->metadata;

        /** @var DefinitionRepository $repository */
        $repository = $this->app->make(DefinitionRepository::class);
        $draft = $repository->createDraft($name, new GraphDefinition($graph->nodes, $graph->connections, $metadata));
        $repository->publish($name, $draft->version);
    }

    private function assertNoRowsWritten(): void
    {
        $this->assertSame(0, FlowRunRecord::query()->count());
        $this->assertSame(0, DB::table('flow_run_nodes')->count());
    }

    public function test_invalid_input_is_refused_before_any_write_on_every_entry_point(): void
    {
        $this->publish('report');
        Queue::fake();

        foreach (['dispatchDefinition', 'runDefinition', 'dryRunDefinition'] as $method) {
            try {
                $this->engine()->{$method}('report', null, ['format' => 'csv', 'month' => '2026-13']);
                $this->fail("{$method} accepted an invalid input");
            } catch (InputSchemaViolationException $e) {
                $this->assertSame(['month' => 'format', 'format' => 'enum'], $e->errors(), $method);
                $this->assertStringNotContainsString('csv', $e->getMessage());
            }
        }

        $this->assertNoRowsWritten();
        Queue::assertNothingPushed();
        $this->assertSame([], ContextProbeNode::$seen);
    }

    public function test_the_run_receives_the_normalized_input_in_the_requested_time_zone(): void
    {
        // 23:30 UTC on 31/12 is already 1 January in Rome.
        Carbon::setTestNow(Carbon::parse('2026-12-31 23:30:00', 'UTC'));
        $this->publish('report');

        $rome = $this->engine()->runDefinition('report', null, ['format' => 'pdf', 'notify' => 'si', 'junk' => 'dropped'], FlowExecutionOptions::make(timezone: 'Europe/Rome'));
        $utc = $this->engine()->runDefinition('report', null, ['format' => 'xlsx']);

        $this->assertSame(['month' => '2026-12', 'notify' => true, 'format' => 'pdf'], FlowRunRecord::query()->findOrFail($rome->runId)->input);
        $this->assertSame(['month' => '2026-11', 'notify' => false, 'format' => 'xlsx'], FlowRunRecord::query()->findOrFail($utc->runId)->input);
        $this->assertSame(['month' => '2026-11', 'notify' => false, 'format' => 'xlsx'], ContextProbeNode::$seen['probe']->runInput);
    }

    public function test_dispatch_queues_the_normalized_input(): void
    {
        Carbon::setTestNow(Carbon::parse('2026-03-10 09:00:00', 'UTC'));
        $this->publish('report');
        Queue::fake();

        $runId = $this->engine()->dispatchDefinition('report', null, ['format' => 'pdf', 'extra' => 1]);

        $expected = ['month' => '2026-02', 'notify' => false, 'format' => 'pdf'];
        $this->assertSame($expected, FlowRunRecord::query()->findOrFail($runId)->input);
        Queue::assertPushed(CoordinatorJob::class, static fn (CoordinatorJob $job): bool => $job->input === $expected);
    }

    public function test_definitions_without_schema_pass_the_input_through(): void
    {
        $this->publish('plain', null);

        $result = $this->engine()->runDefinition('plain', null, ['anything' => ['goes' => true]]);

        $this->assertSame(['anything' => ['goes' => true]], FlowRunRecord::query()->findOrFail($result->runId)->input);
        $this->assertTrue($this->engine()->inputSchema('plain')->isEmpty());
    }

    public function test_input_schema_of_the_published_version(): void
    {
        $this->publish('report');

        $schema = $this->engine()->inputSchema('report');

        $this->assertSame(['month', 'notify', 'format'], array_column($schema->fields(), 'key'));
        $this->assertSame($schema->toArray(), $this->engine()->inputSchema('report', 1)->toArray());
    }

    public function test_publishing_an_invalid_input_schema_is_refused(): void
    {
        $this->expectException(InvalidGraphException::class);
        $this->expectExceptionMessage('Input schema: fields.0.type');

        $this->publish('broken', ['fields' => [['key' => 'x', 'type' => 'file']]]);
    }

    public function test_idempotent_dispatch_returns_the_existing_run_without_queuing(): void
    {
        $this->publish('report');
        Queue::fake();
        $options = FlowExecutionOptions::make(idempotencyKey: 'request:42');

        $first = $this->engine()->dispatchDefinition('report', null, ['format' => 'pdf'], $options);
        $second = $this->engine()->dispatchDefinition('report', null, ['format' => 'xlsx'], $options);

        $this->assertSame($first, $second);
        $this->assertSame(1, FlowRunRecord::query()->count());
        Queue::assertPushedTimes(CoordinatorJob::class, 1);
        $this->assertSame($first, $this->engine()->findRunIdByIdempotencyKey(' request:42 '));
        $this->assertNull($this->engine()->findRunIdByIdempotencyKey('request:43'));
        $this->assertNull($this->engine()->findRunIdByIdempotencyKey('  '));
    }

    public function test_idempotency_key_of_another_definition_is_refused(): void
    {
        $this->publish('report');
        $this->publish('other');
        Queue::fake();
        $options = FlowExecutionOptions::make(idempotencyKey: 'request:7');
        $this->engine()->dispatchDefinition('report', null, ['format' => 'pdf'], $options);

        $this->expectException(FlowExecutionException::class);
        $this->expectExceptionMessage('different flow definition');

        $this->engine()->dispatchDefinition('other', null, ['format' => 'pdf'], $options);
    }

    public function test_idempotent_dispatch_graph(): void
    {
        Queue::fake();
        $graph = new GraphDefinition([new GraphNode('a', 'test.pass', ['in' => ['v' => 1]])], []);
        $options = FlowExecutionOptions::make(idempotencyKey: 'graph-key');

        $first = $this->engine()->dispatchGraph($graph, [], $options, 'adhoc');

        $this->assertSame($first, $this->engine()->dispatchGraph($graph, [], $options, 'adhoc'));
        Queue::assertPushedTimes(CoordinatorJob::class, 1);
    }

    public function test_a_lost_race_on_the_unique_index_returns_the_winning_run(): void
    {
        $this->publish('report');
        Queue::fake();
        $options = FlowExecutionOptions::make(idempotencyKey: 'race-key');
        $winner = $this->engine()->dispatchDefinition('report', null, ['format' => 'pdf'], $options);

        // The loser's pre-check misses (the winner commits right after it),
        // so its insert hits the unique index.
        $this->app->instance(FlowStore::class, $this->storeMissingFirstLookup($this->app->make(FlowStore::class)));

        $loser = $this->engine()->dispatchDefinition('report', null, ['format' => 'pdf'], $options);

        $this->assertSame($winner, $loser);
        $this->assertSame(1, FlowRunRecord::query()->count());
        Queue::assertPushedTimes(CoordinatorJob::class, 1);
    }

    public function test_a_lost_race_against_another_definition_is_refused(): void
    {
        $this->publish('report');
        $this->publish('other');
        Queue::fake();
        $options = FlowExecutionOptions::make(idempotencyKey: 'race-key');
        $this->engine()->dispatchDefinition('report', null, ['format' => 'pdf'], $options);
        $this->app->instance(FlowStore::class, $this->storeMissingFirstLookup($this->app->make(FlowStore::class)));

        $this->expectException(FlowExecutionException::class);

        $this->engine()->dispatchDefinition('other', null, ['format' => 'pdf'], $options);
    }

    public function test_dry_run_preview_runs_handlers_in_dry_mode_and_writes_nothing(): void
    {
        $this->publish('report');

        $result = $this->engine()->dryRunDefinition('report', null, ['format' => 'pdf']);

        $this->assertSame(RunState::Succeeded, $result->state);
        $this->assertTrue(ContextProbeNode::$seen['probe']->dryRun);
        $this->assertSame(['out' => ['id' => 'probe']], $result->nodeOutputs['probe']);
        $this->assertSame(['probe' => 'test.context_probe', 'answer' => 'flow.respond'], $result->nodeTypes);
        $this->assertSame([
            ['node_id' => 'probe', 'type' => 'test.context_probe', 'state' => 'succeeded', 'outputs' => ['out' => ['id' => 'probe']], 'error' => null],
            ['node_id' => 'answer', 'type' => 'flow.respond', 'state' => 'succeeded', 'outputs' => $result->nodeOutputs['answer'], 'error' => null],
        ], $result->effects());
        $this->assertSame('Report ready', $result->response['text'] ?? null);
        $this->assertNoRowsWritten();
    }

    public function test_run_response_is_read_back_from_a_queued_run(): void
    {
        $this->publish('report');
        $this->publish('plain', null, new GraphDefinition([new GraphNode('a', 'test.pass', ['in' => ['v' => 1]])], []));

        $runId = $this->engine()->dispatchDefinition('report', null, ['format' => 'pdf']);
        $plainId = $this->engine()->dispatchDefinition('plain', null, []);

        $this->assertSame(['text' => 'Report ready', 'columns' => [], 'rows' => [], 'attachments' => []], $this->engine()->runResponse($runId));
        $this->assertNull($this->engine()->runResponse($plainId));
        $this->assertNull($this->engine()->runResponse('00000000-0000-4000-8000-000000000000'));
    }

    public function test_run_response_is_null_while_the_run_is_in_progress(): void
    {
        $this->publish('report');
        Queue::fake();

        $runId = $this->engine()->dispatchDefinition('report', null, ['format' => 'pdf']);

        $this->assertNull($this->engine()->runResponse($runId));
    }

    public function test_wait_for_run_returns_at_once_on_a_terminal_run(): void
    {
        Sleep::fake();
        $this->publish('report');
        $runId = $this->engine()->dispatchDefinition('report', null, ['format' => 'pdf']);

        $this->assertSame('succeeded', $this->engine()->waitForRun($runId, 5000));
        Sleep::assertNeverSlept();
    }

    public function test_wait_for_run_gives_up_after_the_timeout(): void
    {
        Sleep::fake();
        $this->publish('report');
        Queue::fake();
        $runId = $this->engine()->dispatchDefinition('report', null, ['format' => 'pdf']);

        $this->assertNull($this->engine()->waitForRun($runId, 1000, 300));
        Sleep::assertSleptTimes(4); // 300 + 300 + 300 + 100 ms
    }

    public function test_wait_for_run_returns_once_the_run_finishes(): void
    {
        Sleep::fake();
        $this->publish('report');
        Queue::fake();
        $runId = $this->engine()->dispatchDefinition('report', null, ['format' => 'pdf']);
        $sleeps = 0;
        Sleep::whenFakingSleep(static function () use (&$sleeps, $runId): void {
            if (++$sleeps === 2) {
                FlowRunRecord::query()->whereKey($runId)->update(['status' => RunState::Failed->value]);
            }
        });

        $this->assertSame('failed', $this->engine()->waitForRun($runId, 10_000, 100));
        Sleep::assertSleptTimes(2);
    }

    public function test_wait_for_an_unknown_run_throws(): void
    {
        $this->expectException(FlowExecutionException::class);

        $this->engine()->waitForRun('00000000-0000-4000-8000-000000000000', 100);
    }

    private function storeMissingFirstLookup(FlowStore $inner): FlowStore
    {
        $runs = new class($inner->runs()) implements RunRepository
        {
            private bool $missed = false;

            public function __construct(private readonly RunRepository $inner) {}

            public function create(array $attributes): FlowRunRecord
            {
                return $this->inner->create($attributes);
            }

            public function update(string $runId, array $attributes): FlowRunRecord
            {
                return $this->inner->update($runId, $attributes);
            }

            public function find(string $runId): ?FlowRunRecord
            {
                return $this->inner->find($runId);
            }

            public function findByIdempotencyKey(string $idempotencyKey): ?FlowRunRecord
            {
                if (! $this->missed) {
                    $this->missed = true;

                    return null;
                }

                return $this->inner->findByIdempotencyKey($idempotencyKey);
            }
        };

        return new class($inner, $runs) implements FlowStore
        {
            public function __construct(private readonly FlowStore $inner, private readonly RunRepository $runs) {}

            public function runs(): RunRepository
            {
                return $this->runs;
            }

            public function runNodes(): RunNodeRepository
            {
                return $this->inner->runNodes();
            }

            public function audit(): AuditRepository
            {
                return $this->inner->audit();
            }

            public function transaction(callable $callback): mixed
            {
                return $this->inner->transaction($callback);
            }
        };
    }
}
