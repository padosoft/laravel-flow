<?php

declare(strict_types=1);

namespace Padosoft\LaravelFlow\Tests\Unit\Executor\Nodes;

use Illuminate\Support\Facades\DB;
use Padosoft\LaravelFlow\Contracts\ConditionFieldResolver;
use Padosoft\LaravelFlow\Executor\GraphRunner;
use Padosoft\LaravelFlow\Executor\State\RunState;
use Padosoft\LaravelFlow\Graph\Connection;
use Padosoft\LaravelFlow\Graph\Exceptions\InvalidGraphException;
use Padosoft\LaravelFlow\Graph\GraphDefinition;
use Padosoft\LaravelFlow\Graph\GraphNode;
use Padosoft\LaravelFlow\Graph\GraphValidator;
use Padosoft\LaravelFlow\Tests\Fixtures\Conditions\ContextFieldResolver;
use Padosoft\LaravelFlow\Tests\Fixtures\GraphNodes\QueueProbeNode;
use Padosoft\LaravelFlow\Tests\Unit\Persistence\PersistenceTestCase;

final class ConditionsNodeTest extends PersistenceTestCase
{
    protected function defineEnvironment($app): void
    {
        parent::defineEnvironment($app);
        $app['config']->set('laravel-flow.persistence.enabled', true);
        $app['config']->set('laravel-flow.nodes.handlers', [QueueProbeNode::class]);
    }

    protected function setUp(): void
    {
        parent::setUp();
        $this->migrateFlowTables();
        QueueProbeNode::reset();
    }

    /**
     * @param  array<string, mixed>  $group
     */
    private function graph(array $group, bool $wireData = false): GraphDefinition
    {
        $nodes = [
            new GraphNode('cond', 'flow.conditions', ['group' => $group]),
            new GraphNode('yes', 'test.probe'),
            new GraphNode('no', 'test.probe'),
        ];
        $connections = [
            new Connection('cond', 'true', 'yes', 'in'),
            new Connection('cond', 'false', 'no', 'in'),
        ];

        if ($wireData) {
            array_unshift($nodes, new GraphNode('src', 'test.probe'));
            $connections[] = new Connection('src', 'out', 'cond', 'in');
        }

        return new GraphDefinition($nodes, $connections);
    }

    private function outputs(string $runId, string $nodeId): mixed
    {
        $raw = DB::table('flow_run_nodes')->where('run_id', $runId)->where('node_id', $nodeId)->value('outputs');

        return is_string($raw) ? json_decode($raw, true) : $raw;
    }

    public function test_node_routes_true_branch_and_passes_data(): void
    {
        $group = ['op' => 'and', 'items' => [['field' => 'ore', 'operator' => 'gt', 'value' => 8]]];

        $result = $this->app->make(GraphRunner::class)->run($this->graph($group), ['ore' => 10, 'nome' => 'Ada']);

        $this->assertSame(RunState::Succeeded, $result->state);
        $this->assertSame(1, QueueProbeNode::count('yes'));
        $this->assertSame(0, QueueProbeNode::count('no'));
        $this->assertSame(['true' => ['ore' => 10, 'nome' => 'Ada']], $this->outputs($result->runId, 'cond'));
    }

    public function test_node_routes_false_branch(): void
    {
        $group = ['op' => 'or', 'items' => [['field' => 'ore', 'operator' => 'gt', 'value' => 8], ['field' => 'nome', 'operator' => 'eq', 'value' => 'Bob']]];

        $result = $this->app->make(GraphRunner::class)->run($this->graph($group), ['ore' => 4, 'nome' => 'Ada']);

        $this->assertSame(0, QueueProbeNode::count('yes'));
        $this->assertSame(1, QueueProbeNode::count('no'));
    }

    public function test_wired_data_is_evaluated_instead_of_run_input(): void
    {
        $group = ['op' => 'and', 'items' => [['field' => 'id', 'operator' => 'eq', 'value' => 'src']]];

        $result = $this->app->make(GraphRunner::class)->run($this->graph($group, wireData: true), ['id' => 'other']);

        $this->assertSame(1, QueueProbeNode::count('yes'));
        $this->assertSame(['true' => ['id' => 'src']], $this->outputs($result->runId, 'cond'));
    }

    public function test_nested_dotted_path_is_read_from_the_data(): void
    {
        $group = ['op' => 'and', 'items' => [['field' => 'persona.sede.nome', 'operator' => 'starts_with', 'value' => 'Fir']]];

        $this->app->make(GraphRunner::class)->run($this->graph($group), ['persona' => ['sede' => ['nome' => 'Firenze']]]);

        $this->assertSame(1, QueueProbeNode::count('yes'));
    }

    public function test_custom_field_resolver_is_used(): void
    {
        $this->app->bind(ConditionFieldResolver::class, ContextFieldResolver::class);
        $group = ['op' => 'and', 'items' => [['field' => 'persona.reparto', 'operator' => 'in', 'value' => ['magazzino']]]];

        $this->app->make(GraphRunner::class)->run($this->graph($group), ['persona' => ['reparto' => 'magazzino']]);

        $this->assertSame(1, QueueProbeNode::count('yes'));
    }

    public function test_dry_run_still_routes(): void
    {
        $group = ['op' => 'and', 'items' => [['field' => 'ore', 'operator' => 'lt', 'value' => 8]]];

        $result = $this->app->make(GraphRunner::class)->run($this->graph($group), ['ore' => 2], dryRun: true);

        $this->assertNotSame(RunState::Failed, $result->state);
    }

    public function test_graph_validator_rejects_invalid_conditions_config(): void
    {
        $group = ['op' => 'and', 'items' => [['field' => 'ore', 'operator' => 'like', 'value' => 8]]];

        try {
            $this->app->make(GraphValidator::class)->validate($this->graph($group));
            $this->fail('expected InvalidGraphException');
        } catch (InvalidGraphException $e) {
            $this->assertStringContainsString('like', $e->getMessage());
        }
    }
}
