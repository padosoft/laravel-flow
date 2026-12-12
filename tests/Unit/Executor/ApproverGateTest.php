<?php

declare(strict_types=1);

namespace Padosoft\LaravelFlow\Tests\Unit\Executor;

use Illuminate\Support\Facades\Date;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Padosoft\LaravelFlow\Approval\AllowTokenHolderApproverResolver;
use Padosoft\LaravelFlow\ApprovalTokenManager;
use Padosoft\LaravelFlow\Contracts\ApproverResolver;
use Padosoft\LaravelFlow\Events\ApprovalExpired;
use Padosoft\LaravelFlow\Events\ApprovalRequested;
use Padosoft\LaravelFlow\Exceptions\ApproverNotAllowedException;
use Padosoft\LaravelFlow\Exceptions\FlowExecutionException;
use Padosoft\LaravelFlow\Executor\GraphRunner;
use Padosoft\LaravelFlow\Executor\GraphRunResult;
use Padosoft\LaravelFlow\Executor\NodeExecutor;
use Padosoft\LaravelFlow\FlowEngine;
use Padosoft\LaravelFlow\Graph\Connection;
use Padosoft\LaravelFlow\Graph\GraphDefinition;
use Padosoft\LaravelFlow\Graph\GraphNode;
use Padosoft\LaravelFlow\Tests\Fixtures\Approval\ConfigApproverResolver;
use Padosoft\LaravelFlow\Tests\Fixtures\GraphNodes\QueueProbeNode;
use Padosoft\LaravelFlow\Tests\Unit\Persistence\PersistenceTestCase;

final class ApproverGateTest extends PersistenceTestCase
{
    protected function defineEnvironment($app): void
    {
        parent::defineEnvironment($app);
        $app['config']->set('laravel-flow.persistence.enabled', true);
        $app['config']->set('laravel-flow.queue.lock_store', 'file');
        $app['config']->set('laravel-flow.queue.default', 'sync');
        $app['config']->set('queue.default', 'sync');
        $app['config']->set('laravel-flow.nodes.handlers', [QueueProbeNode::class]);
        $app['config']->set('laravel-flow.approval.approver_resolver', ConfigApproverResolver::class);
    }

    protected function setUp(): void
    {
        parent::setUp();
        $this->migrateFlowTables();
        QueueProbeNode::reset();
    }

    private function pausedRun(): GraphRunResult
    {
        $graph = new GraphDefinition(
            [new GraphNode('gate', 'flow.approval', ['approver_user_id' => 42]), new GraphNode('after', 'test.probe')],
            [new Connection('gate', 'out', 'after', 'in')],
        );

        return $this->app->make(GraphRunner::class)->run($graph, []);
    }

    private function engine(): FlowEngine
    {
        return $this->app->make(FlowEngine::class);
    }

    public function test_approvers_are_stored_when_the_gate_pauses(): void
    {
        Event::fake([ApprovalRequested::class]);

        $result = $this->pausedRun();

        $row = DB::table('flow_approvals')->where('run_id', $result->runId)->first();
        $this->assertSame([['type' => 'user', 'id' => '42']], json_decode((string) $row->approvers, true));
        Event::assertDispatched(ApprovalRequested::class, fn (ApprovalRequested $e): bool => $e->runId === $result->runId
            && $e->nodeId === 'gate' && $e->approvers === [['type' => 'user', 'id' => '42']] && $e->expiresAt !== null);
    }

    public function test_allowed_actor_resumes_the_run(): void
    {
        $result = $this->pausedRun();

        $run = $this->engine()->resume($result->approvalTokens['gate']->plainTextToken, [], ['user_id' => 42]);

        $this->assertNotSame('paused', $run->status);
        $this->assertSame(1, QueueProbeNode::count('after'));
    }

    public function test_disallowed_actor_gets_exception_and_token_stays_pending(): void
    {
        $result = $this->pausedRun();

        try {
            $this->engine()->resume($result->approvalTokens['gate']->plainTextToken, [], ['user_id' => 7]);
            $this->fail('expected ApproverNotAllowedException');
        } catch (ApproverNotAllowedException $e) {
            $this->assertSame($result->runId, $e->runId);
            $this->assertSame('gate', $e->nodeId);
        }

        $this->assertSame('pending', DB::table('flow_approvals')->where('run_id', $result->runId)->value('status'));
        $this->assertSame('paused', DB::table('flow_runs')->where('id', $result->runId)->value('status'));
        $this->assertSame(0, QueueProbeNode::count('after'));
    }

    public function test_rightful_approver_can_still_approve_after_a_refusal(): void
    {
        $result = $this->pausedRun();
        $token = $result->approvalTokens['gate']->plainTextToken;

        try {
            $this->engine()->resume($token, [], []);
        } catch (ApproverNotAllowedException) {
        }

        $this->engine()->resume($token, [], ['user_id' => '42']);

        $this->assertSame('approved', DB::table('flow_approvals')->where('run_id', $result->runId)->value('status'));
        $this->assertSame(1, QueueProbeNode::count('after'));
    }

    public function test_reject_by_hash_checks_the_approver_too(): void
    {
        $result = $this->pausedRun();
        $hash = ApprovalTokenManager::hashToken($result->approvalTokens['gate']->plainTextToken);

        try {
            $this->engine()->rejectByHash($hash, [], ['user_id' => 1]);
            $this->fail('expected ApproverNotAllowedException');
        } catch (ApproverNotAllowedException) {
        }
        $this->assertSame('pending', DB::table('flow_approvals')->where('run_id', $result->runId)->value('status'));

        $this->engine()->rejectByHash($hash, [], ['user_id' => 42]);
        $this->assertSame('rejected', DB::table('flow_approvals')->where('run_id', $result->runId)->value('status'));
    }

    public function test_expired_token_emits_approval_expired(): void
    {
        $result = $this->pausedRun();
        Event::fake([ApprovalExpired::class]);
        Date::setTestNow(Date::now()->addDays(3));

        try {
            $this->engine()->resume($result->approvalTokens['gate']->plainTextToken, [], ['user_id' => 42]);
            $this->fail('expected an expired-token failure');
        } catch (FlowExecutionException) {
        } finally {
            Date::setTestNow();
        }

        Event::assertDispatched(ApprovalExpired::class, fn (ApprovalExpired $e): bool => $e->runId === $result->runId && $e->nodeId === 'gate');
    }

    public function test_default_resolver_keeps_token_holder_semantics(): void
    {
        $this->app['config']->set('laravel-flow.approval.approver_resolver', AllowTokenHolderApproverResolver::class);
        $this->app->forgetInstance(ApproverResolver::class);
        $this->app->forgetInstance(NodeExecutor::class);
        $this->app->forgetInstance(GraphRunner::class);

        $result = $this->pausedRun();

        $this->assertNull(DB::table('flow_approvals')->where('run_id', $result->runId)->value('approvers'));
        $this->engine()->resume($result->approvalTokens['gate']->plainTextToken);
        $this->assertSame(1, QueueProbeNode::count('after'));
    }
}
