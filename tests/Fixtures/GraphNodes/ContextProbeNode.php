<?php

declare(strict_types=1);

namespace Padosoft\LaravelFlow\Tests\Fixtures\GraphNodes;

use Padosoft\LaravelFlow\Node\Attributes\FlowNode;
use Padosoft\LaravelFlow\Node\Attributes\Input;
use Padosoft\LaravelFlow\Node\Attributes\Output;
use Padosoft\LaravelFlow\Node\FlowNodeHandler;
use Padosoft\LaravelFlow\Node\NodeContext;
use Padosoft\LaravelFlow\Node\NodeResult;
use Padosoft\LaravelFlow\Node\PortType;

/**
 * Records the run-level fields of the NodeContext it was handed.
 */
#[FlowNode(type: 'test.context_probe', category: 'testing')]
final class ContextProbeNode implements FlowNodeHandler
{
    /** @var array<string, NodeContext> */
    public static array $seen = [];

    #[Input(type: PortType::Json, required: false)]
    public array $in = [];

    #[Output(type: PortType::Json)]
    public array $out;

    public function execute(NodeContext $context): NodeResult
    {
        self::$seen[$context->nodeId] = $context;

        return NodeResult::success(['out' => ['id' => $context->nodeId]]);
    }
}
