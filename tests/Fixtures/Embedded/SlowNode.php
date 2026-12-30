<?php

declare(strict_types=1);

namespace Padosoft\LaravelFlow\Tests\Fixtures\Embedded;

use Padosoft\LaravelFlow\Executor\Attributes\Retry;
use Padosoft\LaravelFlow\Node\Attributes\FlowNode;
use Padosoft\LaravelFlow\Node\Attributes\Output;
use Padosoft\LaravelFlow\Node\FlowNodeHandler;
use Padosoft\LaravelFlow\Node\NodeContext;
use Padosoft\LaravelFlow\Node\NodeResult;
use Padosoft\LaravelFlow\Node\PortType;

#[FlowNode(type: 'test.slow', category: 'testing')]
#[Retry(timeout: 1)]
final class SlowNode implements FlowNodeHandler
{
    #[Output(type: PortType::Json)]
    public array $out;

    public function execute(NodeContext $context): NodeResult
    {
        sleep(2);

        return NodeResult::success(['out' => ['ok' => true]]);
    }
}
