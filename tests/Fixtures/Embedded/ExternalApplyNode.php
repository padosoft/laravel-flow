<?php

declare(strict_types=1);

namespace Padosoft\LaravelFlow\Tests\Fixtures\Embedded;

use Illuminate\Support\Facades\DB;
use Padosoft\LaravelFlow\Node\AppliesExternalResult;
use Padosoft\LaravelFlow\Node\Attributes\FlowNode;
use Padosoft\LaravelFlow\Node\Attributes\Output;
use Padosoft\LaravelFlow\Node\DeclaresExternalEffects;
use Padosoft\LaravelFlow\Node\FlowNodeHandler;
use Padosoft\LaravelFlow\Node\NodeContext;
use Padosoft\LaravelFlow\Node\NodeResult;
use Padosoft\LaravelFlow\Node\PortType;

#[FlowNode(type: 'test.external-apply', category: 'testing')]
final class ExternalApplyNode implements AppliesExternalResult, DeclaresExternalEffects, FlowNodeHandler
{
    public static bool $calledInsideTransaction = false;

    public static bool $appliedInsideTransaction = false;

    #[Output(type: PortType::Json)]
    public array $out;

    public function execute(NodeContext $context): NodeResult
    {
        self::$calledInsideTransaction = DB::connection()->transactionLevel() > 0;

        return NodeResult::success(['out' => ['called' => true]]);
    }

    public function apply(NodeContext $context, NodeResult $result): NodeResult
    {
        self::$appliedInsideTransaction = DB::connection()->transactionLevel() > 0;

        DB::table('host_processes')->insert([
            'id' => $context->flowRunId,
            'status' => 'applied',
            'org_id' => $context->executionContext['org_id'] ?? 'org-a',
        ]);

        return $result;
    }
}
