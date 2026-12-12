<?php

declare(strict_types=1);

namespace Padosoft\LaravelFlow\Tests\Fixtures\GraphNodes;

use Padosoft\LaravelFlow\Node\Attributes\FlowNode;
use Padosoft\LaravelFlow\Node\Attributes\Input;
use Padosoft\LaravelFlow\Node\Attributes\Output;
use Padosoft\LaravelFlow\Node\DeclaresTimeout;
use Padosoft\LaravelFlow\Node\FlowNodeHandler;
use Padosoft\LaravelFlow\Node\NodeContext;
use Padosoft\LaravelFlow\Node\NodeResult;
use Padosoft\LaravelFlow\Node\PortType;

/**
 * Sleeps `$sleepMicros` (in small slices, so a signal interrupts it promptly)
 * and declares `$timeout` seconds via DeclaresTimeout.
 */
#[FlowNode(type: 'test.sleep', category: 'testing')]
final class SleepingNode implements DeclaresTimeout, FlowNodeHandler
{
    public static int $sleepMicros = 5_000_000;

    public static int $timeout = 1;

    public static bool $finished = false;

    #[Input(type: PortType::Json, required: false)]
    public array $in = [];

    #[Output(type: PortType::Json)]
    public array $out;

    public function timeoutSeconds(): int
    {
        return self::$timeout;
    }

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
