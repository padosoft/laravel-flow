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
 * Child-flow fixture for flow.repeat: increments `attempt` and reports
 * `unknown` until the configured readyAfter attempt, then `published`.
 */
#[FlowNode(type: 'test.poll', category: 'testing')]
final class PollStatusNode implements FlowNodeHandler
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

        /** @var array<string, mixed> $input */
        $input = $context->inputs['input'] ?? [];
        $attempt = is_numeric($input['attempt'] ?? null) ? (int) $input['attempt'] + 1 : 1;
        $readyAfter = is_numeric($input['readyAfter'] ?? null) ? (int) $input['readyAfter'] : 2;

        return NodeResult::success([
            'attempt' => $attempt,
            'status' => $attempt >= $readyAfter ? 'published' : 'unknown',
            'readyAfter' => $readyAfter,
        ]);
    }
}
