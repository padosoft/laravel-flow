<?php

declare(strict_types=1);

namespace Padosoft\LaravelFlow\Tests\Fixtures\Embedded;

use Illuminate\Support\Facades\DB;
use Padosoft\LaravelFlow\Node\Attributes\FlowNode;
use Padosoft\LaravelFlow\Node\Attributes\Output;
use Padosoft\LaravelFlow\Node\FlowNodeHandler;
use Padosoft\LaravelFlow\Node\NodeContext;
use Padosoft\LaravelFlow\Node\NodeResult;
use Padosoft\LaravelFlow\Node\PortType;

#[FlowNode(type: 'test.domain-write', category: 'testing')]
final class DomainWriteNode implements FlowNodeHandler
{
    public static int $invocations = 0;

    #[Output(type: PortType::Json)]
    public array $out;

    public function execute(NodeContext $context): NodeResult
    {
        self::$invocations++;

        if ($context->dryRun) {
            return NodeResult::dryRunSkipped();
        }

        DB::table('host_processes')->insert([
            'id' => $context->flowRunId,
            'status' => 'written',
            'org_id' => $context->executionContext['org_id'] ?? 'org-a',
        ]);

        return NodeResult::success(['out' => ['written' => true]]);
    }
}
