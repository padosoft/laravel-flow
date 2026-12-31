<?php

declare(strict_types=1);

namespace Padosoft\LaravelFlow\Executor\Nodes;

use Illuminate\Contracts\Config\Repository as ConfigRepository;
use Padosoft\LaravelFlow\Contracts\NodeChildRepository;
use Padosoft\LaravelFlow\Exceptions\FlowLimitExceededException;
use Padosoft\LaravelFlow\Executor\Attributes\Cost;
use Padosoft\LaravelFlow\Executor\ChildFlowRunner;
use Padosoft\LaravelFlow\Executor\Repeat\RepeatCoordinator;
use Padosoft\LaravelFlow\Executor\Repeat\RepeatSpec;
use Padosoft\LaravelFlow\Graph\GraphDefinition;
use Padosoft\LaravelFlow\Node\Attributes\FlowNode;
use Padosoft\LaravelFlow\Node\Attributes\Input;
use Padosoft\LaravelFlow\Node\Attributes\Output;
use Padosoft\LaravelFlow\Node\CompensatableNode;
use Padosoft\LaravelFlow\Node\FlowNodeHandler;
use Padosoft\LaravelFlow\Node\NodeContext;
use Padosoft\LaravelFlow\Node\NodeResult;
use Padosoft\LaravelFlow\Node\PortType;
use Throwable;

/**
 * Built-in control node: runs the published `flow` as a sequential child run
 * until `until` matches the child output, or `maxIterations` is reached.
 * Each iteration is a `flow_node_children` row with a rising `child_index`,
 * so the parent graph stays acyclic. Registered as `flow.repeat`.
 *
 * @api
 */
#[FlowNode(type: 'flow.repeat', category: 'control')]
#[Cost(estimate: ['iterations' => 1])]
final class RepeatNode implements CompensatableNode, FlowNodeHandler
{
    #[Input(type: PortType::Text, required: false)]
    public string $flow = '';

    #[Input(type: PortType::Int, required: false)]
    public int $version = 0;

    /** @var array<string, mixed> */
    #[Input(type: PortType::Json, required: false)]
    public array $input = [];

    /** @var array<mixed> */
    #[Input(type: PortType::Json, required: false)]
    public array $until = [];

    #[Input(type: PortType::Int, required: false)]
    public int $maxIterations = 1;

    #[Input(type: PortType::Int, required: false)]
    public int $delaySeconds = 0;

    /** @var array<string, mixed> */
    #[Input(type: PortType::Json, required: false)]
    public array $backoff = [];

    #[Input(type: PortType::Text, required: false)]
    public string $carry = 'original';

    #[Input(type: PortType::Text, required: false)]
    public string $onExhausted = 'fail';

    #[Input(type: PortType::Text, required: false)]
    public string $onChildFailure = 'fail';

    #[Input(type: PortType::Bool, required: false)]
    public bool $history = false;

    /** @var array<string, mixed> */
    #[Output(type: PortType::Json)]
    public array $result;

    #[Output(type: PortType::Int)]
    public int $iterations;

    #[Output(type: PortType::Text)]
    public string $status;

    /** @var list<mixed> */
    #[Output(type: PortType::Json, key: 'history')]
    public array $historyOut;

    public function __construct(
        private readonly ChildFlowRunner $runner,
        private readonly NodeChildRepository $children,
        private readonly RepeatCoordinator $repeat,
        private readonly ConfigRepository $config,
    ) {}

    public function execute(NodeContext $context): NodeResult
    {
        try {
            if ($context->dryRun) {
                return NodeResult::dryRunSkipped();
            }

            $spec = RepeatSpec::fromInputs(
                $context->inputs,
                $this->intConfig('laravel-flow.repeat.max_iterations', 100),
                $this->intConfig('laravel-flow.repeat.max_delay_seconds', 86400),
                $this->intConfig('laravel-flow.repeat.history_limit', 50),
            );

            if ($context->maxFanOut !== null && $spec->maxIterations > $context->maxFanOut) {
                return NodeResult::failed(new FlowLimitExceededException(
                    FlowLimitExceededException::MAX_FAN_OUT,
                    $context->maxFanOut,
                    $spec->maxIterations,
                ));
            }

            $graph = $this->runner->loadGraph($spec->flow, $spec->version);

            if ($context->queued) {
                return $this->repeat->advanceQueued($context, $spec, $graph);
            }

            return $this->runSync($context, $spec, $graph);
        } catch (Throwable $e) {
            return NodeResult::failed($e);
        }
    }

    public function compensate(NodeContext $context): void
    {
        $this->repeat->compensateIterations($context->flowRunId, $context->nodeId, $context->queued);
    }

    /**
     * @param  GraphDefinition  $graph
     */
    private function runSync(NodeContext $context, RepeatSpec $spec, $graph): NodeResult
    {
        while (true) {
            $rows = $this->children->forParent($context->flowRunId, $context->nodeId);
            $decision = $this->repeat->inspect($spec, $rows);

            if ($decision['kind'] === 'paused') {
                return NodeResult::paused();
            }

            if ($decision['kind'] === 'done') {
                return $decision['result'];
            }

            if ($decision['kind'] === 'delay') {
                $this->runner->recordPending(
                    $context->flowRunId,
                    $context->nodeId,
                    $decision['index'],
                    $spec->flow,
                    $spec->version,
                    $decision['input'],
                );

                return NodeResult::pausedUntil(
                    $this->repeat->resumeAt($decision['seconds']),
                    [...$decision['progress'], 'phase' => 'delay', 'next_index' => $decision['index']],
                );
            }

            $index = $decision['index'];
            $input = $decision['input'];
            $outcome = $this->runner->runInlineAllowPause(
                $context->flowRunId,
                $context->nodeId,
                $graph,
                $spec->flow,
                $spec->version,
                $input,
                $index,
            );

            if ($outcome['paused']) {
                return NodeResult::paused();
            }

            $rows = $this->children->forParent($context->flowRunId, $context->nodeId);
            $after = $this->repeat->afterIteration($spec, $rows, $outcome['succeeded'], $outcome['output'], $outcome['status']);

            if ($after['kind'] === 'done') {
                return $after['result'];
            }

            if ($after['kind'] === 'delay') {
                $this->runner->recordPending(
                    $context->flowRunId,
                    $context->nodeId,
                    $after['index'],
                    $spec->flow,
                    $spec->version,
                    $after['input'],
                );

                return NodeResult::pausedUntil(
                    $this->repeat->resumeAt($after['seconds']),
                    [...$after['progress'], 'phase' => 'delay', 'next_index' => $after['index']],
                );
            }
        }
    }

    private function intConfig(string $key, int $default): int
    {
        $value = $this->config->get($key, $default);

        return is_numeric($value) && (int) $value >= 1 ? (int) $value : $default;
    }
}
