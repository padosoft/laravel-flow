<?php

declare(strict_types=1);

namespace Padosoft\LaravelFlow\Executor\Jobs;

use Illuminate\Bus\Queueable;
use Illuminate\Cache\ArrayStore;
use Illuminate\Contracts\Bus\Dispatcher as BusDispatcher;
use Illuminate\Contracts\Cache\Factory as CacheFactory;
use Illuminate\Contracts\Cache\LockProvider;
use Illuminate\Contracts\Config\Repository as ConfigRepository;
use Illuminate\Contracts\Container\Container;
use Illuminate\Contracts\Queue\ShouldQueueAfterCommit;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Support\Facades\Date;
use Illuminate\Support\Facades\Log;
use Padosoft\LaravelFlow\Contracts\ExecutionContextResolver;
use Padosoft\LaravelFlow\Contracts\FlowStore;
use Padosoft\LaravelFlow\Embedded\JobTenant;
use Padosoft\LaravelFlow\Executor\NodeExecutor;
use Padosoft\LaravelFlow\Executor\NodeRouting;
use Padosoft\LaravelFlow\Executor\RunScope;
use Padosoft\LaravelFlow\Executor\State\NodeState;
use Padosoft\LaravelFlow\Graph\GraphDefinition;
use Padosoft\LaravelFlow\Graph\GraphNode;
use Padosoft\LaravelFlow\Node\DeclaresQueue;
use RuntimeException;
use Throwable;

/**
 * Executes a single graph node that a {@see CoordinatorJob} has claimed, then
 * re-dispatches the coordinator to advance the run.
 *
 * Idempotency is DB-derived: a node executes ONLY while its `flow_run_nodes`
 * row is `running` — the state a coordinator sets by winning the pending ->
 * running claim. A row that is pending (never claimed), paused, or already
 * terminal is never (re-)entered, so a duplicate/retried job cannot run a
 * finished or paused node twice and cannot bypass the claim. A per-node cache
 * lock additionally serializes concurrent execution: a duplicate that cannot
 * take the lock releases for retry without executing. A node still `running`
 * whose lock is HELD is an in-flight/orphaned node — the recovery attempt cannot
 * take the lock and does not re-enter the handler; genuine dead-worker recovery
 * happens only once the lock TTL frees the lock (taking it is the proof the
 * prior executor is gone). Node handlers must therefore be idempotent, exactly
 * as v1 queued flows require.
 *
 * @internal
 */
final class NodeJob implements ShouldQueueAfterCommit
{
    use InteractsWithQueue;
    use Queueable;

    /**
     * @param  array<string, mixed>  $input
     * @param  array<string, mixed>  $executionContext  host context captured when the run started; restored before any query
     * @param  array<string, mixed>  $metadata
     * @param  string|null  $runQueue  the run's queue, used for the coordinator and timer jobs when this node job runs on a queue of its own ({@see DeclaresQueue})
     */
    public function __construct(
        public string $runId,
        public string $nodeId,
        public GraphDefinition $graph,
        public string $definitionName,
        public array $input,
        ?string $queue = null,
        public ?string $lockStore = null,
        public int $lockSeconds = 3600,
        public int $lockRetrySeconds = 30,
        public array $executionContext = [],
        public array $metadata = [],
        public ?string $runQueue = null,
        public bool $ownQueue = false,
        public ?int $maxFanOut = null,
        public ?string $rootRunId = null,
        public ?string $domainId = null,
        public ?string $tenantId = null,
    ) {
        if ($queue !== null) {
            $this->onQueue($queue);
        }
    }

    public function handle(ExecutionContextResolver $context, Container $container): void
    {
        // Restore the host context (tenant) BEFORE resolving the store or
        // reading the node row: both live in the context's database.
        $context->restore($this->executionContext, function () use ($container): void {
            JobTenant::activate($container, $this->executionContext, $this->tenantId);
            $this->process(
                $container->make(NodeExecutor::class),
                $container->make(FlowStore::class),
                $container->make(CacheFactory::class),
                $container->make(ConfigRepository::class),
                $container->make(BusDispatcher::class),
            );
        });
    }

    private function process(
        NodeExecutor $executor,
        FlowStore $store,
        CacheFactory $cache,
        ConfigRepository $config,
        BusDispatcher $bus,
    ): void {
        $repository = $cache->store($this->lockStore);
        $lockStore = $repository->getStore();

        if ($lockStore instanceof ArrayStore && ! $this->allowsProcessLocalLocks($config)) {
            throw new RuntimeException('Laravel Flow queued execution requires a shared cache lock store; the array store is process-local.');
        }

        if (! ($lockStore instanceof LockProvider)) {
            throw new RuntimeException('Laravel Flow queued execution requires a cache store that supports atomic locks.');
        }

        // A node executes only while it is `running` — i.e. a coordinator won the
        // pending -> running claim and dispatched this job. A row that is still
        // pending (never claimed), paused, or already terminal must NOT (re-)enter
        // the handler: this both prevents a paused/finished node from running twice
        // and preserves the coordinator's claim invariant. Nudge the coordinator
        // so the run keeps advancing, then return.
        if (! $this->nodeIsRunning($store)) {
            $this->dispatchCoordinator($bus);

            return;
        }

        $lock = $lockStore->lock($this->lockKey(), $this->lockSeconds());

        if (! $lock->get()) {
            // Another worker owns this node (or an orphaned run still holds the
            // lock within its TTL): release for retry without executing and let
            // the owner advance the run.
            $this->release($this->lockRetrySeconds());

            return;
        }

        try {
            if (! $this->nodeIsRunning($store)) {
                $this->dispatchCoordinator($bus);

                return;
            }

            $sequenceOf = $this->sequenceOf();
            $connections = NodeRouting::connectionsInto($this->graph, $this->nodeId, $sequenceOf);

            $execution = $executor->execute(
                $this->runId,
                $this->definitionName,
                $this->nodeFor(),
                $connections,
                // A node with no incoming wires (a root) has no upstream to route
                // from, so skip the persistence read entirely.
                $connections === [] ? [] : $this->upstreamOutputs($store),
                false,
                $sequenceOf[$this->nodeId] ?? 0,
                $store,
                true,
                new RunScope($this->input, $this->executionContext, $this->metadata, $this->rootRunId ?? $this->runId, $this->maxFanOut),
            );

            // A node that paused on a timer (NodeResult::pausedUntil()) has its
            // resume_at persisted; schedule the delayed job that completes it.
            // Best-effort: a dispatch failure must not fail the node job —
            // `flow:resume-due-timers` resumes the timer from the persisted row.
            if ($execution->resumeAt !== null) {
                $this->scheduleTimerResume($bus, $config, $execution->resumeAt);
            }

            $this->dispatchCoordinator($bus);
        } finally {
            $lock->release();
        }
    }

    /**
     * The run's queue: coordinator and timer jobs go back there even when this
     * node job ran on a queue of its own.
     */
    private function runQueue(): ?string
    {
        return $this->ownQueue ? $this->runQueue : $this->queue;
    }

    public function lockKey(): string
    {
        return 'laravel-flow:node:'.$this->runId.':'.$this->nodeId;
    }

    /**
     * @phpstan-impure The persisted node state changes as other workers advance the run.
     */
    private function nodeIsRunning(FlowStore $store): bool
    {
        $state = $store->runNodes()->states($this->runId)[$this->nodeId] ?? NodeState::Pending;

        return $state === NodeState::Running;
    }

    private function scheduleTimerResume(BusDispatcher $bus, ConfigRepository $config, \DateTimeImmutable $resumeAt): void
    {
        $remaining = max(0, $resumeAt->getTimestamp() - Date::now()->getTimestamp());
        $cap = max(1, (int) $config->get('laravel-flow.executor.timer_max_job_delay_seconds', 900));

        try {
            $bus->dispatch((new ResumeTimerJob($this->runId, $this->nodeId, $this->runQueue(), $this->executionContext))->delay(min($remaining, $cap)));
        } catch (Throwable $e) {
            // Exception CLASS and code only — a queue/DB exception message can
            // embed the payload.
            Log::warning('laravel-flow: could not schedule the timer resume job; flow:resume-due-timers will resume it.', [
                'run_id' => $this->runId,
                'node_id' => $this->nodeId,
                'exception' => $e::class,
                'code' => $e->getCode(),
            ]);
        }
    }

    private function nodeFor(): GraphNode
    {
        $node = $this->graph->node($this->nodeId);

        if ($node === null) {
            throw new RuntimeException("Laravel Flow queued node '{$this->nodeId}' is not part of its run graph.");
        }

        $isRoot = ! isset(NodeRouting::nodesWithIncoming($this->graph)[$this->nodeId]);

        return NodeRouting::seedRootInput($node, $isRoot, $this->input);
    }

    /**
     * Upstream node outputs, read back from persistence (each node runs in its
     * own job, so this is the only shared channel). Under enabled redaction the
     * stored outputs are redacted, so a queued downstream node routes off the
     * redacted value — consistent with "read DTOs return whatever is stored".
     * Redaction is off by default, so queued routing is byte-exact.
     *
     * @return array<string, array<string, mixed>>
     */
    private function upstreamOutputs(FlowStore $store): array
    {
        /** @var array<string, array<string, mixed>> $outputs */
        $outputs = [];

        foreach ($store->runNodes()->forRun($this->runId) as $row) {
            if (is_array($row->outputs)) {
                $outputs[(string) $row->node_id] = $row->outputs;
            }
        }

        return $outputs;
    }

    /**
     * @return array<string, int>
     */
    private function sequenceOf(): array
    {
        return array_flip($this->graph->topologicalOrder());
    }

    private function dispatchCoordinator(BusDispatcher $bus): void
    {
        $bus->dispatch(new CoordinatorJob(
            runId: $this->runId,
            graph: $this->graph,
            definitionName: $this->definitionName,
            input: $this->input,
            queue: $this->runQueue(),
            lockStore: $this->lockStore,
            lockSeconds: $this->lockSeconds,
            lockRetrySeconds: $this->lockRetrySeconds,
            executionContext: $this->executionContext,
            metadata: $this->metadata,
        ));
    }

    private function lockSeconds(): int
    {
        return max(1, $this->lockSeconds);
    }

    private function lockRetrySeconds(): int
    {
        return max(1, min($this->lockSeconds(), $this->lockRetrySeconds));
    }

    private function allowsProcessLocalLocks(ConfigRepository $config): bool
    {
        $connection = $this->job?->getConnectionName();

        if (! is_string($connection) || $connection === '') {
            $connection = $config->get('queue.default');
        }

        if (! is_string($connection) || $connection === '') {
            return false;
        }

        return $config->get('queue.connections.'.$connection.'.driver') === 'sync';
    }
}
