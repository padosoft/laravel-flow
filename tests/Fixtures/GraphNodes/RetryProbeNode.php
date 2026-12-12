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
use RuntimeException;

/**
 * Retry fixture: counts invocations per node id, records the context it got
 * (idempotency key, execution context, input) and fails while its node id is
 * listed in `$failOn`.
 */
#[FlowNode(type: 'test.retry_probe', category: 'testing')]
final class RetryProbeNode implements FlowNodeHandler
{
    /** @var array<string, int> */
    public static array $invocations = [];

    /** @var array<string, list<NodeContext>> */
    public static array $contexts = [];

    /** @var list<string> */
    public static array $failOn = [];

    /** Fails a child run whose run input `value` equals this. */
    public static mixed $failOnValue = null;

    #[Input(type: PortType::Json, required: false)]
    public array $in = [];

    #[Output(type: PortType::Json)]
    public array $out;

    public static function reset(): void
    {
        self::$invocations = [];
        self::$contexts = [];
        self::$failOn = [];
        self::$failOnValue = null;
    }

    public function execute(NodeContext $context): NodeResult
    {
        self::$invocations[$context->nodeId] = (self::$invocations[$context->nodeId] ?? 0) + 1;
        self::$contexts[$context->nodeId][] = $context;

        if (in_array($context->nodeId, self::$failOn, true)
            || (self::$failOnValue !== null && ($context->runInput['value'] ?? null) === self::$failOnValue)) {
            return NodeResult::failed(new RuntimeException("{$context->nodeId} failed"));
        }

        return NodeResult::success(['out' => ['from' => $context->nodeId, 'got' => $context->inputs['in'] ?? null]]);
    }
}
