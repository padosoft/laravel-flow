<?php

declare(strict_types=1);

namespace Padosoft\LaravelFlow\Executor;

use Closure;
use DateTimeImmutable;
use Illuminate\Contracts\Bus\Dispatcher as BusDispatcher;
use Illuminate\Database\ConnectionInterface;
use Illuminate\Database\ConnectionResolverInterface;
use Padosoft\LaravelFlow\Broadcasting\GraphProgressBroadcaster;
use Padosoft\LaravelFlow\Contracts\ConditionalRunRepository;
use Padosoft\LaravelFlow\Contracts\FlowStore;
use Padosoft\LaravelFlow\Contracts\LockableFlowStore;
use Padosoft\LaravelFlow\Contracts\RepeatTimerRepository;
use Padosoft\LaravelFlow\Contracts\TimerRepository;
use Padosoft\LaravelFlow\Exceptions\FlowExecutionException;
use Padosoft\LaravelFlow\Executor\Jobs\CoordinatorJob;
use Padosoft\LaravelFlow\Executor\State\NodeState;
use Padosoft\LaravelFlow\Executor\State\RunState;
use Padosoft\LaravelFlow\Graph\GraphSerializer;
use Padosoft\LaravelFlow\Node\NodeResult;

/**
 * Completes a due timer node ({@see NodeResult::pausedUntil()}) and re-enters
 * the SAME {@see CoordinatorJob} every other queued advancement uses, so a
 * resumed timer inherits readiness, claiming, finalize and saga behaviour
 * unchanged — exactly as {@see GraphApprovalCoordinator} does for an approval.
 *
 * The whole decision runs under the run's `flow_runs` row lock (the same lock
 * {@see QueueGraphCoordinator::advance()} takes), so it serialises with
 * finalize, and every guard is a no-op rather than an error: a duplicate job, a
 * late job after a cancel, a node that is not a paused timer, or a run that has
 * already ended all end in {@see TimerResumeOutcome::noop()}. The node flip is
 * a compare-and-set in {@see TimerRepository::resumeTimer()}, so at most one
 * caller ever flips it. A caller that finds a timer ALREADY flipped re-enters
 * the coordinator instead of stopping, so a transient failure to enqueue it
 * (after the flip committed) is recovered by the job's own retry.
 *
 * @internal
 */
final class TimerResumer
{
    /**
     * @param  Closure(): DateTimeImmutable  $clock
     */
    public function __construct(
        private readonly ConnectionResolverInterface $connections,
        private readonly FlowStore $store,
        private readonly Closure $clock,
        private readonly BusDispatcher $bus,
        private readonly ?string $connectionName = null,
        private readonly ?string $queue = null,
        private readonly ?string $lockStore = null,
        private readonly int $lockSeconds = 3600,
        private readonly int $lockRetrySeconds = 30,
        private readonly ?GraphProgressBroadcaster $progressBroadcaster = null,
    ) {}

    public function resume(string $runId, string $nodeId): TimerResumeOutcome
    {
        $timers = $this->store->runNodes();

        if (! $timers instanceof TimerRepository) {
            return TimerResumeOutcome::noop();
        }

        $outcome = TimerResumeOutcome::noop();
        $dispatch = null;
        $announce = false;
        $sequence = 0;
        $nodeType = '';

        $this->store->transaction(function () use ($timers, $runId, $nodeId, &$outcome, &$dispatch, &$announce, &$sequence, &$nodeType): void {
            $this->lockRun($runId);

            $run = $this->store->runs()->find($runId);

            if ($run === null || ! is_array($run->graph) || $run->graph === []) {
                return;
            }

            $runState = RunState::tryFrom((string) $run->status);

            // A finished or cancelled run never resumes a timer.
            if ($runState === null || $runState->isTerminal()) {
                return;
            }

            $graph = (new GraphSerializer)->fromArray($run->graph);
            $repeatDelay = ($graph->node($nodeId)->type ?? '') === 'flow.repeat';

            if ($repeatDelay && ! $timers instanceof RepeatTimerRepository) {
                throw new FlowExecutionException(
                    'flow.repeat delay requires the run-node store to implement RepeatTimerRepository so a due delay re-opens the node instead of completing it.',
                );
            }

            if ($repeatDelay && ! $this->repeatPauseIsDelay($runId, $nodeId)) {
                return;
            }

            $dueAt = $timers->pendingTimer($runId, $nodeId);

            if ($dueAt === null) {
                // No pending timer. If the node is a timer that an EARLIER attempt
                // already completed, that attempt may have committed the flip and
                // then failed to enqueue the coordinator (a transient queue
                // outage): the run would be stuck for good, because nothing else
                // ever advances it. Re-driving is safe — the coordinator is
                // idempotent (claims are compare-and-set) — so a retry of the
                // job, or a duplicate, just re-enters it. Anything else (a
                // cancelled node, an approval pause, an unknown node) is a no-op.
                $reopened = $repeatDelay
                    && $timers instanceof RepeatTimerRepository
                    && $timers->isReopenedRepeatTimer($runId, $nodeId);

                if (! $timers->isResumedTimer($runId, $nodeId) && ! $reopened) {
                    return;
                }
            } else {
                $now = ($this->clock)();

                if ($dueAt > $now) {
                    $outcome = TimerResumeOutcome::notDue($dueAt);

                    return;
                }

                if ($repeatDelay && $timers instanceof RepeatTimerRepository) {
                    if (! $timers->reopenRepeatTimer($runId, $nodeId, $now)) {
                        return;
                    }
                } elseif (! $timers->resumeTimer($runId, $nodeId, $now)) {
                    return;
                }

                // Only the attempt that actually flipped the node announces it.
                $announce = ! $repeatDelay;
            }

            // A run finalized as `paused` (nothing else in flight) goes back to
            // `running`. A run that is still `running` because a parallel
            // branch is executing is left alone — the coordinator advances it.
            if ($runState === RunState::Paused) {
                $runs = $this->store->runs();

                if ($runs instanceof ConditionalRunRepository) {
                    $runs->updateWhereStatus($runId, RunState::Paused->value, ['status' => RunState::Running->value]);
                } else {
                    $runs->update($runId, ['status' => RunState::Running->value]);
                }
            }

            $position = array_search($nodeId, $graph->topologicalOrder(), true);
            $sequence = $position === false ? 0 : (int) $position;
            $nodeType = $graph->node($nodeId)->type ?? '';

            if ($repeatDelay) {
                $existing = [];

                foreach ($this->store->runNodes()->forRun($runId) as $row) {
                    $existing[(string) $row->node_id] = true;
                }

                $sequenceOf = array_flip($graph->topologicalOrder());

                foreach ($graph->nodes as $graphNode) {
                    if (isset($existing[$graphNode->id])) {
                        continue;
                    }

                    $this->store->runNodes()->createOrUpdate($runId, $graphNode->id, [
                        'node_type' => $graphNode->type,
                        'sequence' => $sequenceOf[$graphNode->id] ?? 0,
                        'status' => NodeState::Pending->value,
                        'dry_run_skipped' => false,
                    ]);
                }
            }

            $dispatch = new CoordinatorJob(
                runId: $runId,
                graph: $graph,
                definitionName: (string) $run->definition_name,
                input: is_array($run->input) ? $run->input : [],
                queue: $run->queue ?? $this->queue,
                lockStore: $this->lockStore,
                lockSeconds: $this->lockSeconds,
                lockRetrySeconds: $this->lockRetrySeconds,
                executionContext: is_array($run->execution_context) ? $run->execution_context : [],
                metadata: is_array($run->metadata) ? $run->metadata : [],
            );
            $outcome = TimerResumeOutcome::resumed();
        });

        // Announce and dispatch AFTER the lock is released and the flip is
        // committed: a subscriber never sees a transition before it is durable,
        // and a coordinator never runs against an uncommitted node row.
        if ($dispatch instanceof CoordinatorJob) {
            if ($announce) {
                $this->progressBroadcaster?->nodeTransitioned($runId, $nodeId, $nodeType, NodeState::Succeeded, $sequence);
            }

            // If this throws, the flip is already committed; the job retry (or a
            // duplicate) lands in the re-drive branch above rather than a no-op.
            $this->bus->dispatch($dispatch);
        }

        return $outcome;
    }

    private function connection(): ConnectionInterface
    {
        $name = $this->store instanceof LockableFlowStore
            ? $this->store->connectionName()
            : $this->connectionName;

        return $this->connections->connection($name);
    }

    private function repeatPauseIsDelay(string $runId, string $nodeId): bool
    {
        foreach ($this->store->runNodes()->forRun($runId) as $node) {
            if ($node->node_id !== $nodeId) {
                continue;
            }

            $outputs = is_array($node->outputs) ? $node->outputs : [];

            return ($outputs['phase'] ?? null) === 'delay' && $node->resume_at !== null;
        }

        return false;
    }

    private function lockRun(string $runId): void
    {
        if ($this->store instanceof LockableFlowStore) {
            $this->store->lockRunForUpdate($runId);

            return;
        }

        $this->connection()->table('flow_runs')->where('id', $runId)->lockForUpdate()->first();
    }
}
