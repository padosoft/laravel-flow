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
 * First invocation succeeds with status unknown. The second pauses, so a
 * repeat delay can be followed by a paused child.
 */
#[FlowNode(type: 'test.pause_second', category: 'testing')]
final class PauseOnSecondPollNode implements FlowNodeHandler
{
    public static int $invocations = 0;

    /** @var array<string, mixed> */
    #[Input(type: PortType::Json, required: false)]
    public array $input = [];

    #[Output(type: PortType::Int)]
    public int $attempt;

    #[Output(type: PortType::Text)]
    public string $status;

    public function execute(NodeContext $context): NodeResult
    {
        self::$invocations++;

        if (self::$invocations >= 2) {
            return NodeResult::paused();
        }

        return NodeResult::success([
            'attempt' => 1,
            'status' => 'unknown',
        ]);
    }
}
