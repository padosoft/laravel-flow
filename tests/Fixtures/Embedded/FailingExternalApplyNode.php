<?php

declare(strict_types=1);

namespace Padosoft\LaravelFlow\Tests\Fixtures\Embedded;

use Padosoft\LaravelFlow\Node\AppliesExternalResult;
use Padosoft\LaravelFlow\Node\Attributes\FlowNode;
use Padosoft\LaravelFlow\Node\Attributes\Output;
use Padosoft\LaravelFlow\Node\DeclaresExternalEffects;
use Padosoft\LaravelFlow\Node\FlowNodeHandler;
use Padosoft\LaravelFlow\Node\NodeContext;
use Padosoft\LaravelFlow\Node\NodeResult;
use Padosoft\LaravelFlow\Node\PortType;
use RuntimeException;

#[FlowNode(type: 'test.external-apply-fail', category: 'testing')]
final class FailingExternalApplyNode implements AppliesExternalResult, DeclaresExternalEffects, FlowNodeHandler
{
    public static bool $applied = false;

    #[Output(type: PortType::Json)]
    public array $out;

    public function execute(NodeContext $context): NodeResult
    {
        return NodeResult::failed(new RuntimeException('external call failed'));
    }

    public function apply(NodeContext $context, NodeResult $result): NodeResult
    {
        self::$applied = true;

        return $result;
    }
}
