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
use RuntimeException;

#[FlowNode(type: 'test.flaky', category: 'testing')]
#[Retry(tries: 2, backoff: 0)]
final class FlakyThenSucceedsNode implements FlowNodeHandler
{
    public static int $invocations = 0;

    #[Output(type: PortType::Json)]
    public array $out;

    public function execute(NodeContext $context): NodeResult
    {
        self::$invocations++;

        if (self::$invocations === 1) {
            throw new RuntimeException('transient');
        }

        return NodeResult::success(['out' => ['ok' => true]]);
    }
}
