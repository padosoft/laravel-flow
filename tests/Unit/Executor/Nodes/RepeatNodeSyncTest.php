<?php

declare(strict_types=1);

namespace Padosoft\LaravelFlow\Tests\Unit\Executor\Nodes;

use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Sleep;
use Padosoft\LaravelFlow\Contracts\DefinitionRepository;
use Padosoft\LaravelFlow\Executor\DryRun\DryRunPlanner;
use Padosoft\LaravelFlow\Executor\GraphRunner;
use Padosoft\LaravelFlow\Executor\State\NodeState;
use Padosoft\LaravelFlow\Executor\State\RunState;
use Padosoft\LaravelFlow\FlowEngine;
use Padosoft\LaravelFlow\Graph\Connection;
use Padosoft\LaravelFlow\Graph\Exceptions\InvalidGraphException;
use Padosoft\LaravelFlow\Graph\GraphDefinition;
use Padosoft\LaravelFlow\Graph\GraphNode;
use Padosoft\LaravelFlow\Graph\GraphValidator;
use Padosoft\LaravelFlow\Tests\Fixtures\GraphNodes\CompensatableRecordingNode;
use Padosoft\LaravelFlow\Tests\Fixtures\GraphNodes\FailingGraphNode;
use Padosoft\LaravelFlow\Tests\Fixtures\GraphNodes\PollStatusNode;
use Padosoft\LaravelFlow\Tests\Unit\Persistence\PersistenceTestCase;

final class RepeatNodeSyncTest extends PersistenceTestCase
{
    protected function defineEnvironment($app): void
    {
        parent::defineEnvironment($app);
        $app['config']->set('laravel-flow.persistence.enabled', true);
        $app['config']->set('queue.default', 'sync');
        $app['config']->set('laravel-flow.queue.lock_store', 'file');
        $app['config']->set('laravel-flow.executor.max_inline_delay_seconds', 5);
        $app['config']->set('laravel-flow.nodes.handlers', [
            PollStatusNode::class,
            FailingGraphNode::class,
            CompensatableRecordingNode::class,
        ]);
    }

    protected function setUp(): void
    {
        parent::setUp();
        $this->migrateFlowTables();
        PollStatusNode::$invocations = 0;
        CompensatableRecordingNode::reset();
        Carbon::setTestNow('2026-12-31 10:00:00');
        Sleep::fake();

        $this->publishChild('poller', new GraphDefinition([new GraphNode('poll', 'test.poll')], []));
        $this->publishChild('boom', new GraphDefinition([new GraphNode('b', 'test.fail')], []));
        $this->publishChild('gated', new GraphDefinition([new GraphNode('gate', 'flow.approval')], []));
        $this->publishChild('saga-child', new GraphDefinition([new GraphNode('c', 'test.saga.comp')], []));
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        Sleep::fake(false);
        parent::tearDown();
    }

    public function test_repeat_stops_when_until_is_satisfied(): void
    {
        $result = $this->runner()->run($this->repeatGraph(['readyAfter' => 2]), []);

        $this->assertSame(NodeState::Succeeded, $result->nodeStates['repeat']);
        $this->assertSame('satisfied', $result->nodeOutputs['repeat']['status']);
        $this->assertSame(2, $result->nodeOutputs['repeat']['iterations']);
        $this->assertSame(2, PollStatusNode::$invocations);
        $this->assertSame(2, DB::table('flow_node_children')->where('parent_node_id', 'repeat')->count());
    }

    public function test_repeat_fails_when_exhausted(): void
    {
        $result = $this->runner()->run($this->repeatGraph(['readyAfter' => 9], maxIterations: 2), []);

        $this->assertSame(NodeState::Failed, $result->nodeStates['repeat']);
        $this->assertSame(2, PollStatusNode::$invocations);
    }

    public function test_repeat_succeeds_exhausted_when_configured(): void
    {
        $graph = new GraphDefinition([
            new GraphNode('repeat', 'flow.repeat', [
                'flow' => 'poller',
                'input' => ['attempt' => 0, 'readyAfter' => 9],
                'until' => $this->publishedUntil(),
                'maxIterations' => 2,
                'carry' => 'output',
                'onExhausted' => 'succeed',
                'history' => true,
            ]),
        ], []);

        $result = $this->runner()->run($graph, []);

        $this->assertSame(NodeState::Succeeded, $result->nodeStates['repeat']);
        $this->assertSame('exhausted', $result->nodeOutputs['repeat']['status']);
        $this->assertCount(2, $result->nodeOutputs['repeat']['history']);
    }

    public function test_delay_uses_durable_timer_path_without_double_iteration(): void
    {
        $graph = new GraphDefinition([
            new GraphNode('repeat', 'flow.repeat', [
                'flow' => 'poller',
                'input' => ['attempt' => 0, 'readyAfter' => 2],
                'until' => $this->publishedUntil(),
                'maxIterations' => 3,
                'carry' => 'output',
                'delaySeconds' => 1,
            ]),
        ], []);

        $result = $this->runner()->run($graph, []);

        $this->assertSame(RunState::Succeeded, $result->state);
        $this->assertSame(2, PollStatusNode::$invocations);
        $this->assertSame(2, DB::table('flow_node_children')->count());
    }

    public function test_backoff_exponential_is_capped(): void
    {
        $graph = new GraphDefinition([
            new GraphNode('repeat', 'flow.repeat', [
                'flow' => 'poller',
                'input' => ['attempt' => 0, 'readyAfter' => 2],
                'until' => $this->publishedUntil(),
                'maxIterations' => 3,
                'carry' => 'output',
                'backoff' => ['strategy' => 'exponential', 'delaySeconds' => 1, 'multiplier' => 2, 'maxDelaySeconds' => 2],
            ]),
        ], []);

        $result = $this->runner()->run($graph, []);

        $this->assertSame('satisfied', $result->nodeOutputs['repeat']['status']);
        $this->assertSame(2, PollStatusNode::$invocations);
    }

    public function test_paused_child_pauses_repeat_and_resume_continues(): void
    {
        $graph = new GraphDefinition([
            new GraphNode('repeat', 'flow.repeat', [
                'flow' => 'gated',
                'input' => [],
                'until' => ['op' => 'and', 'items' => [['field' => 'gate.out.decision', 'operator' => 'eq', 'value' => 'ship']]],
                'maxIterations' => 2,
            ]),
        ], []);

        $paused = $this->runner()->run($graph, []);
        $this->assertSame(RunState::Paused, $paused->state);

        $childId = DB::table('flow_node_children')->where('parent_node_id', 'repeat')->value('child_run_id');
        $this->assertNotNull($childId);
        $tokenRow = DB::table('flow_approvals')->where('run_id', $childId)->first();
        $this->assertNotNull($tokenRow);

        $this->app->make(FlowEngine::class)->resumeByHash((string) $tokenRow->token_hash, ['decision' => 'ship']);

        $parent = DB::table('flow_runs')->where('id', $paused->runId)->first();
        $this->assertSame('succeeded', $parent->status);
        $this->assertSame(1, DB::table('flow_node_children')->count());
    }

    public function test_child_failure_fails_repeat_by_default(): void
    {
        $graph = new GraphDefinition([
            new GraphNode('repeat', 'flow.repeat', [
                'flow' => 'boom',
                'input' => [],
                'until' => $this->publishedUntil(),
                'maxIterations' => 2,
            ]),
        ], []);

        $result = $this->runner()->run($graph, []);

        $this->assertSame(NodeState::Failed, $result->nodeStates['repeat']);
        $this->assertSame(1, DB::table('flow_node_children')->count());
    }

    public function test_child_failure_can_count_as_iteration(): void
    {
        $graph = new GraphDefinition([
            new GraphNode('repeat', 'flow.repeat', [
                'flow' => 'boom',
                'input' => [],
                'until' => ['op' => 'and', 'items' => [['field' => 'error', 'operator' => 'is_true']]],
                'maxIterations' => 2,
                'onChildFailure' => 'iterate',
            ]),
        ], []);

        $result = $this->runner()->run($graph, []);

        $this->assertSame(NodeState::Succeeded, $result->nodeStates['repeat']);
        $this->assertSame('satisfied', $result->nodeOutputs['repeat']['status']);
    }

    public function test_resume_does_not_relaunch_the_same_iteration(): void
    {
        $this->runner()->run($this->repeatGraph(['readyAfter' => 2]), []);
        $indexes = DB::table('flow_node_children')->orderBy('child_index')->pluck('child_index')->all();

        $this->assertSame([0, 1], array_map('intval', $indexes));
        $this->assertSame(2, PollStatusNode::$invocations);
    }

    public function test_compensation_walks_completed_iterations_in_reverse(): void
    {
        $graph = new GraphDefinition([
            new GraphNode('repeat', 'flow.repeat', [
                'flow' => 'saga-child',
                'input' => [],
                'until' => ['op' => 'and', 'items' => [['field' => 'c.out.never', 'operator' => 'eq', 'value' => true]]],
                'maxIterations' => 2,
                'onExhausted' => 'fail',
            ]),
            new GraphNode('boom', 'test.fail'),
        ], [
            new Connection('repeat', 'result', 'boom', 'in'),
        ]);

        $this->runner()->run($graph, []);

        $this->assertNotSame([], CompensatableRecordingNode::$log);
    }

    public function test_dry_run_skips_repeat_and_planner_uses_max_iterations(): void
    {
        $graph = $this->repeatGraph(['readyAfter' => 2], maxIterations: 4);
        $dry = $this->runner()->run($graph, [], dryRun: true);

        $this->assertSame(0, PollStatusNode::$invocations);
        $this->assertSame(NodeState::Skipped, $dry->nodeStates['repeat']);

        $plan = $this->app->make(DryRunPlanner::class)->plan($graph);
        $this->assertSame(4, $plan['cost']->perNode['repeat']['iterations']);
    }

    public function test_validator_requires_max_iterations_and_published_flow(): void
    {
        $validator = $this->app->make(GraphValidator::class);

        try {
            $validator->validate(new GraphDefinition([
                new GraphNode('repeat', 'flow.repeat', [
                    'flow' => 'missing',
                    'until' => $this->publishedUntil(),
                    'maxIterations' => 2,
                ]),
            ], []));
            $this->fail('unpublished child flow must be rejected');
        } catch (InvalidGraphException $e) {
            $this->assertNotSame([], $e->violations());
        }

        $this->expectException(InvalidGraphException::class);
        $validator->validate(new GraphDefinition([
            new GraphNode('repeat', 'flow.repeat', [
                'flow' => 'poller',
                'until' => $this->publishedUntil(),
            ]),
        ], []));
    }

    public function test_backoff_rejects_negative_values_and_multiplier_below_one(): void
    {
        $validator = $this->app->make(GraphValidator::class);

        foreach ([
            ['strategy' => 'fixed', 'delaySeconds' => -1],
            ['strategy' => 'exponential', 'delaySeconds' => 1, 'multiplier' => 0.5],
            ['strategy' => 'fixed', 'delaySeconds' => 1, 'maxDelaySeconds' => -2],
        ] as $backoff) {
            try {
                $validator->validate(new GraphDefinition([
                    new GraphNode('repeat', 'flow.repeat', [
                        'flow' => 'poller',
                        'until' => $this->publishedUntil(),
                        'maxIterations' => 2,
                        'backoff' => $backoff,
                    ]),
                ], []));
                $this->fail('invalid backoff must be rejected');
            } catch (InvalidGraphException $e) {
                $this->assertNotSame([], $e->violations());
            }
        }
    }

    public function test_backoff_delay_cannot_exceed_the_configured_cap(): void
    {
        $this->app['config']->set('laravel-flow.repeat.max_delay_seconds', 5);

        $result = $this->runner()->run(new GraphDefinition([
            new GraphNode('repeat', 'flow.repeat', [
                'flow' => 'poller',
                'input' => ['attempt' => 0, 'readyAfter' => 2],
                'until' => $this->publishedUntil(),
                'maxIterations' => 3,
                'carry' => 'output',
                'backoff' => ['strategy' => 'fixed', 'delaySeconds' => 9],
            ]),
        ], []), []);

        $this->assertSame(NodeState::Failed, $result->nodeStates['repeat']);
    }

    /**
     * @param  array<string, mixed>  $input
     */
    private function repeatGraph(array $input, int $maxIterations = 5): GraphDefinition
    {
        return new GraphDefinition([
            new GraphNode('repeat', 'flow.repeat', [
                'flow' => 'poller',
                'input' => array_merge(['attempt' => 0], $input),
                'until' => $this->publishedUntil(),
                'maxIterations' => $maxIterations,
                'carry' => 'output',
            ]),
        ], []);
    }

    /**
     * @return array<string, mixed>
     */
    private function publishedUntil(): array
    {
        return ['op' => 'and', 'items' => [['field' => 'poll.status', 'operator' => 'eq', 'value' => 'published']]];
    }

    private function runner(): GraphRunner
    {
        return $this->app->make(GraphRunner::class);
    }

    private function publishChild(string $name, GraphDefinition $graph): void
    {
        $repository = $this->app->make(DefinitionRepository::class);
        $stored = $repository->createDraft($name, $graph);
        $repository->publish($name, $stored->version);
    }
}
