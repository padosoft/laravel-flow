<?php

declare(strict_types=1);

namespace Padosoft\LaravelFlow\Tests\Fixtures\Embedded;

use Illuminate\Support\Facades\DB;
use Padosoft\LaravelFlow\Node\Attributes\FlowNode;
use Padosoft\LaravelFlow\Node\FlowNodeHandler;
use Padosoft\LaravelFlow\Node\NodeContext;
use Padosoft\LaravelFlow\Node\NodeResult;
use RuntimeException;

#[FlowNode(type: 'test.crash-after-write', category: 'testing')]
final class CrashAfterDomainWriteNode implements FlowNodeHandler
{
    public function execute(NodeContext $context): NodeResult
    {
        DB::table('host_processes')->insert([
            'id' => $context->flowRunId,
            'status' => 'partial',
            'org_id' => $context->executionContext['org_id'] ?? 'org-a',
        ]);

        throw new RuntimeException('simulated crash between handler write and node persist');
    }
}
