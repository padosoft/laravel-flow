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
 * Sleeps like SleepingNode but declares no timeout of its own: only the
 * executor-wide node_timeout_seconds applies (checked cooperatively, as in 2.x).
 */
#[FlowNode(type: 'test.plain_sleep', category: 'testing')]
final class PlainSleepingNode implements FlowNodeHandler
{
    public static int $sleepMicros = 1_200_000;

    public static bool $finished = false;

    #[Input(type: PortType::Json, required: false)]
    public array $in = [];

    #[Output(type: PortType::Json)]
    public array $out;

    public function execute(NodeContext $context): NodeResult
    {
        $deadline = hrtime(true) + self::$sleepMicros * 1000;

        while (hrtime(true) < $deadline) {
            usleep(10_000);
        }

        self::$finished = true;

        return NodeResult::success(['out' => ['slept' => true]]);
    }
}
