<?php

declare(strict_types=1);

namespace Padosoft\LaravelFlow\Tests\Unit\Embedded;

use Illuminate\Support\Facades\DB;
use Padosoft\LaravelFlow\Contracts\DefinitionRepository;
use Padosoft\LaravelFlow\Contracts\ExecutionContextResolver;
use Padosoft\LaravelFlow\Contracts\FlowStore;
use Padosoft\LaravelFlow\Contracts\TenantStamp;
use Padosoft\LaravelFlow\Embedded\ArrayTenantStamp;
use Padosoft\LaravelFlow\Executor\State\RunState;
use Padosoft\LaravelFlow\FlowEngine;
use Padosoft\LaravelFlow\Graph\GraphDefinition;
use Padosoft\LaravelFlow\Graph\GraphNode;
use Padosoft\LaravelFlow\Tests\Fixtures\Embedded\HostContextResolver;
use Padosoft\LaravelFlow\Tests\Fixtures\GraphNodes\PollStatusNode;
use Padosoft\LaravelFlow\Tests\Unit\Persistence\PersistenceTestCase;

final class RepeatEmbeddedTest extends PersistenceTestCase
{
    protected function defineEnvironment($app): void
    {
        parent::defineEnvironment($app);
        $app['config']->set('laravel-flow.persistence.enabled', true);
        $app['config']->set('laravel-flow.persistence.mode', 'embedded');
        $app['config']->set('laravel-flow.persistence.tenant_key', 'org_id');
        $app['config']->set('laravel-flow.default_storage', 'testing');
        $app['config']->set('queue.default', 'sync');
        $app['config']->set('laravel-flow.nodes.handlers', [PollStatusNode::class]);
    }

    protected function setUp(): void
    {
        parent::setUp();
        $this->migrateFlowTables();
        (require __DIR__.'/../../../database/migrations/2026_12_30_000001_add_embedded_mode_columns.php')->up();
        PollStatusNode::$invocations = 0;

        $stamp = new ArrayTenantStamp('org_id');
        $stamp->setTenantId('org-a');
        $this->app->instance(TenantStamp::class, $stamp);
        $this->app->instance(ExecutionContextResolver::class, new HostContextResolver($stamp));
        $this->app->forgetInstance(FlowStore::class);
        $this->app->forgetInstance(FlowEngine::class);

        $repository = $this->app->make(DefinitionRepository::class);
        $stored = $repository->createDraft('poller', new GraphDefinition([new GraphNode('poll', 'test.poll')], []));
        $repository->publish('poller', $stored->version);
    }

    public function test_embedded_repeat_stamps_tenant_on_parent_and_children(): void
    {
        $graph = new GraphDefinition([
            new GraphNode('repeat', 'flow.repeat', [
                'flow' => 'poller',
                'input' => ['attempt' => 0, 'readyAfter' => 2],
                'until' => ['op' => 'and', 'items' => [['field' => 'poll.status', 'operator' => 'eq', 'value' => 'published']]],
                'maxIterations' => 3,
                'carry' => 'output',
            ]),
        ], []);

        $result = $this->app->make(FlowEngine::class)->runGraph($graph, []);

        $this->assertSame(RunState::Succeeded, $result->state);
        $this->assertSame('org-a', DB::table('flow_runs')->where('id', $result->runId)->value('org_id'));

        $childIds = DB::table('flow_node_children')->where('run_id', $result->runId)->pluck('child_run_id');
        $this->assertCount(2, $childIds);

        foreach ($childIds as $childId) {
            $this->assertSame('org-a', DB::table('flow_runs')->where('id', $childId)->value('org_id'));
        }
    }
}
