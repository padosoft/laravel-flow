<?php

declare(strict_types=1);

namespace Padosoft\LaravelFlow\Executor\Repeat;

use Closure;
use DateTimeImmutable;
use Illuminate\Contracts\Bus\Dispatcher as BusDispatcher;
use Illuminate\Contracts\Config\Repository as ConfigRepository;
use Illuminate\Database\Eloquent\Collection;
use Padosoft\LaravelFlow\Conditions\ConditionEvaluator;
use Padosoft\LaravelFlow\Conditions\InputPathFieldResolver;
use Padosoft\LaravelFlow\Contracts\FlowStore;
use Padosoft\LaravelFlow\Contracts\NodeChildRepository;
use Padosoft\LaravelFlow\Executor\ChildFlowRunner;
use Padosoft\LaravelFlow\Executor\GraphSaga;
use Padosoft\LaravelFlow\Executor\Jobs\ResumeTimerJob;
use Padosoft\LaravelFlow\Executor\State\NodeState;
use Padosoft\LaravelFlow\Executor\State\RunState;
use Padosoft\LaravelFlow\FlowContext;
use Padosoft\LaravelFlow\Graph\GraphDefinition;
use Padosoft\LaravelFlow\Graph\GraphSerializer;
use Padosoft\LaravelFlow\Models\FlowNodeChildRecord;
use Padosoft\LaravelFlow\Node\NodeContext;
use Padosoft\LaravelFlow\Node\NodeResult;
use RuntimeException;
use Throwable;

/**
 * Sequential until-loop over child runs for `flow.repeat`. The parent graph
 * stays acyclic: each iteration is a ledger row keyed by (run, node, index).
 *
 * @internal
 */
final class RepeatCoordinator
{
    /**
     * @param  Closure(): DateTimeImmutable  $clock
     */
    public function __construct(
        private readonly ChildFlowRunner $runner,
        private readonly NodeChildRepository $children,
        private readonly FlowStore $store,
        private readonly GraphSaga $saga,
        private readonly ConfigRepository $config,
        private readonly Closure $clock,
        private readonly ?BusDispatcher $bus = null,
        private readonly ?string $queue = null,
    ) {}

    /**
     * @param  Collection<int, FlowNodeChildRecord>  $rows
     * @return array{kind: 'paused'}|array{kind: 'done', result: NodeResult}|array{kind: 'delay', seconds: int, progress: array<string, mixed>, index: int, input: array<string, mixed>}|array{kind: 'run', index: int, input: array<string, mixed>}
     */
    public function inspect(RepeatSpec $spec, Collection $rows): array
    {
        if ($rows->isEmpty()) {
            return ['kind' => 'run', 'index' => 0, 'input' => $spec->input];
        }

        $last = $rows->last();
        $status = (string) $last->status;

        if (in_array($status, ['pending', NodeState::Running->value, RunState::Paused->value], true)) {
            if ($status === 'pending') {
                return ['kind' => 'run', 'index' => (int) $last->child_index, 'input' => is_array($last->input) ? $last->input : $spec->input];
            }

            $childRunId = $last->child_run_id;

            if (is_string($childRunId) && $childRunId !== '') {
                $child = $this->store->runs()->find($childRunId);
                $childState = $child !== null ? RunState::tryFrom((string) $child->status) : null;

                if ($childState === RunState::Paused || $childState === RunState::Running || $childState === RunState::Pending) {
                    return ['kind' => 'paused'];
                }

                if ($childState !== null && $childState->isTerminal()) {
                    $output = is_array($child->output) ? $child->output : [];
                    $this->children->completeChild($childRunId, $childState->value, $output, ($this->clock)());
                    $rows = $this->children->forParent((string) $last->run_id, (string) $last->parent_node_id);

                    return $this->afterIteration($spec, $rows, $childState === RunState::Succeeded, $output, $childState->value);
                }
            }

            return ['kind' => 'paused'];
        }

        return $this->afterIteration(
            $spec,
            $rows,
            $status === RunState::Succeeded->value,
            is_array($last->outputs) ? $last->outputs : [],
            $status,
        );
    }

    /**
     * @param  Collection<int, FlowNodeChildRecord>  $rows
     * @param  array<string, mixed>  $output
     * @return array{kind: 'done', result: NodeResult}|array{kind: 'delay', seconds: int, progress: array<string, mixed>, index: int, input: array<string, mixed>}|array{kind: 'run', index: int, input: array<string, mixed>}
     */
    public function afterIteration(RepeatSpec $spec, Collection $rows, bool $succeeded, array $output, string $status): array
    {
        $iterations = $rows->count();
        $evalOutput = $succeeded ? $output : $this->errorOutput($output, $status);

        if (! $succeeded && $spec->onChildFailure === RepeatSpec::ON_CHILD_FAILURE_FAIL) {
            return ['kind' => 'done', 'result' => NodeResult::failed(new RuntimeException('A child run of flow.repeat failed.'))];
        }

        if ($this->untilMatches($spec, $evalOutput)) {
            return ['kind' => 'done', 'result' => NodeResult::success($this->outputs($spec, $rows, $output, $iterations, 'satisfied'))];
        }

        if ($iterations >= $spec->maxIterations) {
            if ($spec->onExhausted === RepeatSpec::ON_EXHAUSTED_SUCCEED) {
                return ['kind' => 'done', 'result' => NodeResult::success($this->outputs($spec, $rows, $output, $iterations, 'exhausted'))];
            }

            return ['kind' => 'done', 'result' => NodeResult::failed(new RuntimeException('flow.repeat exhausted maxIterations without satisfying until.'))];
        }

        $delay = $spec->delayAfterIteration($iterations);
        $progress = $this->outputs($spec, $rows, $output, $iterations, 'running');
        $next = [
            'index' => $iterations,
            'input' => $this->carryInput($spec, $output),
        ];

        if ($delay > 0) {
            return ['kind' => 'delay', 'seconds' => $delay, 'progress' => $progress, ...$next];
        }

        return ['kind' => 'run', ...$next];
    }

    public function advanceQueued(NodeContext $context, RepeatSpec $spec, GraphDefinition $graph): NodeResult
    {
        $rows = $this->children->forParent($context->flowRunId, $context->nodeId);
        $decision = $this->inspect($spec, $rows);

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

            return NodeResult::pausedUntil($this->resumeAt($decision['seconds']), $decision['progress']);
        }

        $this->runner->recordPending(
            $context->flowRunId,
            $context->nodeId,
            $decision['index'],
            $spec->flow,
            $spec->version,
            $decision['input'],
        );
        $this->runner->spawnNextIfUnderCap($context->flowRunId, $context->nodeId, 1, $graph);

        return NodeResult::paused();
    }

    /**
     * Handle a terminal child of a `flow.repeat` parent. Returns a Join-style
     * outcome: null when the parent stays paused, or a finished parent state.
     *
     * @param  array<string, mixed>|null  $childOutputs
     * @return array{finished: bool, state: NodeState, outputs: array<string, mixed>}|null
     */
    public function childCompleted(string $parentRunId, string $parentNodeId, string $childStatus, ?array $childOutputs): ?array
    {
        $parent = $this->store->runs()->find($parentRunId);

        if ($parent === null || ! is_array($parent->graph)) {
            return null;
        }

        $graph = (new GraphSerializer)->fromArray($parent->graph);
        $node = $graph->node($parentNodeId);

        if ($node === null || $node->type !== 'flow.repeat') {
            return null;
        }

        $spec = RepeatSpec::fromInputs(
            $node->config,
            $this->intConfig('laravel-flow.repeat.max_iterations', 100),
            $this->intConfig('laravel-flow.repeat.max_delay_seconds', 86400),
            $this->intConfig('laravel-flow.repeat.history_limit', 50),
        );

        $rows = $this->children->forParent($parentRunId, $parentNodeId);
        $succeeded = $childStatus === RunState::Succeeded->value;
        $output = $childOutputs ?? [];
        $decision = $this->afterIteration($spec, $rows, $succeeded, $output, $childStatus);

        if ($decision['kind'] === 'done') {
            $result = $decision['result'];
            $state = $result->success ? NodeState::Succeeded : NodeState::Failed;
            $this->store->runNodes()->createOrUpdate($parentRunId, $parentNodeId, [
                'node_type' => 'flow.repeat',
                'status' => $state->value,
                'outputs' => $result->success ? $result->outputs : null,
                'error_class' => $result->error instanceof Throwable ? $result->error::class : null,
                'error_message' => $result->error?->getMessage(),
                'finished_at' => ($this->clock)(),
                'resume_at' => null,
            ]);

            return ['finished' => true, 'state' => $state, 'outputs' => $result->outputs];
        }

        if ($decision['kind'] === 'delay') {
            $this->runner->recordPending($parentRunId, $parentNodeId, $decision['index'], $spec->flow, $spec->version, $decision['input']);
            $resumeAt = $this->resumeAt($decision['seconds']);
            $this->store->runNodes()->createOrUpdate($parentRunId, $parentNodeId, [
                'node_type' => 'flow.repeat',
                'status' => NodeState::Paused->value,
                'outputs' => $decision['progress'],
                'resume_at' => $resumeAt,
            ]);
            $this->scheduleTimer($parentRunId, $parentNodeId, $resumeAt, is_array($parent->execution_context) ? $parent->execution_context : []);

            return null;
        }

        $childGraph = $this->runner->loadGraph($spec->flow, $spec->version);
        $this->runner->recordPending($parentRunId, $parentNodeId, $decision['index'], $spec->flow, $spec->version, $decision['input']);
        $this->runner->spawnNextIfUnderCap($parentRunId, $parentNodeId, 1, $childGraph);

        return null;
    }

    public function resumeAt(int $seconds): DateTimeImmutable
    {
        return ($this->clock)()->modify('+'.$seconds.' seconds');
    }

    public function compensateIterations(string $runId, string $nodeId, bool $queued): void
    {
        $rows = $this->children->forParent($runId, $nodeId);
        $ordered = $rows->sortByDesc(static fn (FlowNodeChildRecord $row): int => (int) $row->child_index);

        foreach ($ordered as $row) {
            if ((string) $row->status !== RunState::Succeeded->value || ! is_string($row->child_run_id) || $row->child_run_id === '') {
                continue;
            }

            $child = $this->store->runs()->find($row->child_run_id);

            if ($child === null || ! is_array($child->graph)) {
                continue;
            }

            $graph = (new GraphSerializer)->fromArray($child->graph);
            $states = [];
            $outputs = [];

            foreach ($this->store->runNodes()->forRun($row->child_run_id) as $nodeRow) {
                $state = NodeState::tryFrom((string) $nodeRow->status) ?? NodeState::Pending;
                $states[(string) $nodeRow->node_id] = $state;

                if ($state === NodeState::Succeeded && is_array($nodeRow->outputs)) {
                    $outputs[(string) $nodeRow->node_id] = $nodeRow->outputs;
                }
            }

            $this->saga->compensate(
                $row->child_run_id,
                (string) $child->definition_name,
                $graph,
                $states,
                $outputs,
                GraphSaga::STRATEGY_REVERSE_ORDER,
                is_array($child->input) ? $child->input : [],
                $queued,
            );
        }
    }

    /**
     * @param  array<string, mixed>  $output
     */
    private function untilMatches(RepeatSpec $spec, array $output): bool
    {
        $fields = new InputPathFieldResolver;
        $context = new FlowContext('repeat', $spec->flow, $spec->input, [], false);

        return ConditionEvaluator::evaluate(
            $spec->until,
            static fn (string $field): mixed => $fields->value($field, $output, $context),
        );
    }

    /**
     * @param  array<string, mixed>  $output
     * @return array<string, mixed>
     */
    private function errorOutput(array $output, string $status): array
    {
        return [
            'error' => true,
            'status' => $status,
            'output' => $output,
        ];
    }

    /**
     * @param  array<string, mixed>  $output
     * @return array<string, mixed>
     */
    private function carryInput(RepeatSpec $spec, array $output): array
    {
        $carried = $this->flattenChildOutput($output);

        return match ($spec->carry) {
            RepeatSpec::CARRY_OUTPUT => $carried,
            RepeatSpec::CARRY_MERGE => array_merge($spec->input, $carried),
            default => $spec->input,
        };
    }

    /**
     * @param  array<string, mixed>  $output
     * @return array<string, mixed>
     */
    private function flattenChildOutput(array $output): array
    {
        if (count($output) === 1) {
            $only = reset($output);

            if (is_array($only)) {
                /** @var array<string, mixed> $only */
                return $only;
            }
        }

        return $output;
    }

    /**
     * @param  Collection<int, FlowNodeChildRecord>  $rows
     * @param  array<string, mixed>  $lastOutput
     * @return array<string, mixed>
     */
    private function outputs(RepeatSpec $spec, Collection $rows, array $lastOutput, int $iterations, string $status): array
    {
        $payload = [
            'result' => $lastOutput,
            'iterations' => $iterations,
            'status' => $status,
        ];

        if ($spec->includeHistory) {
            $history = [];

            foreach ($rows as $row) {
                $history[] = [
                    'index' => (int) $row->child_index,
                    'status' => (string) $row->status,
                    'child_run_id' => $row->child_run_id,
                ];

                if (count($history) >= $spec->historyLimit) {
                    break;
                }
            }

            $payload['history'] = $history;
        }

        return $payload;
    }

    /**
     * @param  array<string, mixed>  $executionContext
     */
    private function scheduleTimer(string $runId, string $nodeId, DateTimeImmutable $resumeAt, array $executionContext): void
    {
        if ($this->bus === null) {
            return;
        }

        $remaining = max(0, $resumeAt->getTimestamp() - ($this->clock)()->getTimestamp());
        $cap = max(1, (int) $this->config->get('laravel-flow.executor.timer_max_job_delay_seconds', 900));

        try {
            $this->bus->dispatch((new ResumeTimerJob($runId, $nodeId, $this->queue, $executionContext))->delay(min($remaining, $cap)));
        } catch (Throwable) {
            // Sweeper is the safety net.
        }
    }

    private function intConfig(string $key, int $default): int
    {
        $value = $this->config->get($key, $default);

        return is_numeric($value) && (int) $value >= 1 ? (int) $value : $default;
    }
}
