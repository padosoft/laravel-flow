<?php

declare(strict_types=1);

namespace Padosoft\LaravelFlow\Tests\Fixtures\GraphNodes;

use Padosoft\LaravelFlow\Node\Attributes\FlowNode;
use Padosoft\LaravelFlow\Node\Attributes\Output;
use Padosoft\LaravelFlow\Node\DeclaresQueue;
use Padosoft\LaravelFlow\Node\FlowNodeHandler;
use Padosoft\LaravelFlow\Node\NodeContext;
use Padosoft\LaravelFlow\Node\NodeResult;
use Padosoft\LaravelFlow\Node\PortType;

#[FlowNode(type: 'test.own_queue', category: 'testing')]
final class QueuedOnOwnQueueNode implements DeclaresQueue, FlowNodeHandler
{
    #[Output(type: PortType::Json)]
    public array $out;

    public function queue(): ?string
    {
        return 'automazioni-ai';
    }

    public function execute(NodeContext $context): NodeResult
    {
        return NodeResult::success(['out' => []]);
    }
}
