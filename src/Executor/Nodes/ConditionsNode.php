<?php

declare(strict_types=1);

namespace Padosoft\LaravelFlow\Executor\Nodes;

use Padosoft\LaravelFlow\Conditions\ConditionEvaluator;
use Padosoft\LaravelFlow\Contracts\ConditionFieldResolver;
use Padosoft\LaravelFlow\FlowContext;
use Padosoft\LaravelFlow\Node\Attributes\FlowNode;
use Padosoft\LaravelFlow\Node\Attributes\Input;
use Padosoft\LaravelFlow\Node\Attributes\Output;
use Padosoft\LaravelFlow\Node\FlowNodeHandler;
use Padosoft\LaravelFlow\Node\NodeContext;
use Padosoft\LaravelFlow\Node\NodeResult;
use Padosoft\LaravelFlow\Node\PortType;

/**
 * Built-in `flow.conditions`: evaluates a nested AND/OR `group` (from config,
 * see {@see ConditionEvaluator}) against its `in` data — the run input when
 * `in` is unwired — and routes the data, unchanged, to the `true` or `false`
 * output. Field values come from the bound {@see ConditionFieldResolver}.
 * Pure, so it also runs in a dry run.
 *
 * @api
 */
#[FlowNode(type: 'flow.conditions', category: 'control')]
final class ConditionsNode implements FlowNodeHandler
{
    /** @var array<string, mixed> */
    #[Input(type: PortType::Json, required: true)]
    public array $group = [];

    /** @var array<mixed> */
    #[Input(type: PortType::Json, required: false)]
    public array $in = [];

    /** @var array<mixed> */
    #[Output(type: PortType::Json, key: 'true')]
    public array $whenTrue;

    /** @var array<mixed> */
    #[Output(type: PortType::Json, key: 'false')]
    public array $whenFalse;

    public function __construct(private readonly ConditionFieldResolver $fields) {}

    public function execute(NodeContext $context): NodeResult
    {
        $group = $context->inputs['group'] ?? null;
        $data = array_key_exists('in', $context->inputs) && is_array($context->inputs['in'])
            ? $context->inputs['in']
            : $context->runInput;

        $flowContext = new FlowContext($context->flowRunId, $context->definitionName, $context->runInput, [], $context->dryRun);
        $fields = $this->fields;

        $matched = ConditionEvaluator::evaluate(
            is_array($group) ? $group : [],
            static fn (string $field): mixed => $fields->value($field, $data, $flowContext),
        );

        return NodeResult::branch(['true' => $data, 'false' => $data], [$matched ? 'true' : 'false']);
    }
}
