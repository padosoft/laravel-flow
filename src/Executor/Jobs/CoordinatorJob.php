<?php

declare(strict_types=1);

namespace Padosoft\LaravelFlow\Executor\Jobs;

use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Bus\Dispatcher as BusDispatcher;
use Illuminate\Contracts\Container\Container;
use Illuminate\Contracts\Queue\ShouldQueueAfterCommit;
use Illuminate\Queue\InteractsWithQueue;
use Padosoft\LaravelFlow\Contracts\ExecutionContextResolver;
use Padosoft\LaravelFlow\Embedded\JobTenant;
use Padosoft\LaravelFlow\Executor\NodeResolver;
use Padosoft\LaravelFlow\Executor\QueueGraphCoordinator;
use Padosoft\LaravelFlow\Graph\GraphDefinition;
use Padosoft\LaravelFlow\Node\DeclaresQueue;
use Throwable;

/**
 * Advances a queued graph run one pass: it asks the {@see QueueGraphCoordinator}
 * to resolve readiness, mark blocked nodes and atomically claim ready ones
 * (serialized by a run row lock), then dispatches one {@see NodeJob} per node it
 * exclusively claimed. Duplicate delivery is safe — the coordinator's
 * compare-and-set means a re-run claims nothing already claimed and dispatches
 * zero duplicate node jobs; when every node is terminal the coordinator
 * finalizes the run and no further jobs are dispatched.
 *
 * @internal
 */
final class CoordinatorJob implements ShouldQueueAfterCommit
{
    use InteractsWithQueue;
    use Queueable;

    /**
     * @param  array<string, mixed>  $input
     * @param  array<string, mixed>  $executionContext  host context captured when the run started; restored before any query
     * @param  array<string, mixed>  $metadata  run metadata, handed on to node jobs
     */
    public function __construct(
        public string $runId,
        public GraphDefinition $graph,
        public string $definitionName,
        public array $input,
        ?string $queue = null,
        public ?string $lockStore = null,
        public int $lockSeconds = 3600,
        public int $lockRetrySeconds = 30,
        public array $executionContext = [],
        public array $metadata = [],
        public ?string $domainId = null,
        public ?string $tenantId = null,
    ) {
        $this->domainId ??= isset($executionContext['domain_id']) && is_string($executionContext['domain_id']) ? $executionContext['domain_id'] : null;
        $this->tenantId ??= isset($executionContext['tenant']) && is_string($executionContext['tenant'])
            ? $executionContext['tenant']
            : (isset($executionContext['org_id']) && is_string($executionContext['org_id']) ? $executionContext['org_id'] : null);
        if ($queue !== null) {
            $this->onQueue($queue);
        }
    }

    public function handle(ExecutionContextResolver $context, Container $container): void
    {
        // Restore the host context (tenant) BEFORE resolving anything that may
        // touch the database: the run row lives in the context's database.
        $context->restore($this->executionContext, function () use ($container): void {
            JobTenant::activate($container, $this->executionContext, $this->tenantId);
            $this->advance($container->make(QueueGraphCoordinator::class), $container->make(BusDispatcher::class), $container->make(NodeResolver::class));
        });
    }

    private function advance(QueueGraphCoordinator $coordinator, BusDispatcher $bus, NodeResolver $resolver): void
    {
        $decision = $coordinator->advance($this->runId, $this->graph);
        $dispatched = 0;

        try {
            foreach ($decision->claimed as $nodeId) {
                $ownQueue = $this->nodeQueue($resolver, $nodeId);
                $bus->dispatch(new NodeJob(
                    runId: $this->runId,
                    nodeId: $nodeId,
                    graph: $this->graph,
                    definitionName: $this->definitionName,
                    input: $this->input,
                    queue: $ownQueue ?? $this->queue,
                    lockStore: $this->lockStore,
                    lockSeconds: $this->lockSeconds,
                    lockRetrySeconds: $this->lockRetrySeconds,
                    executionContext: $this->executionContext,
                    metadata: $this->metadata,
                    runQueue: $this->queue,
                    ownQueue: $ownQueue !== null,
                    maxFanOut: $decision->maxFanOut,
                    rootRunId: $decision->rootRunId,
                    domainId: $this->domainId,
                    tenantId: $this->tenantId,
                ));
                $dispatched++;
            }
        } catch (Throwable $e) {
            // The claims committed (pending -> running) but a node job could not
            // be enqueued; release the claims we did not dispatch so a retry of
            // this coordinator re-claims and re-dispatches them instead of
            // leaving those nodes stuck `running` with no job in flight.
            foreach (array_slice($decision->claimed, $dispatched) as $nodeId) {
                $coordinator->releaseClaim($this->runId, $nodeId);
            }

            throw $e;
        }
    }

    /**
     * The queue a node handler asks for via {@see DeclaresQueue}, or null for
     * the run's queue. A node that cannot be resolved here falls back to the
     * run's queue; its node job records the resolution failure.
     */
    private function nodeQueue(NodeResolver $resolver, string $nodeId): ?string
    {
        $node = $this->graph->node($nodeId);

        if ($node === null) {
            return null;
        }

        try {
            $handler = $resolver->resolve($node)->handler;
        } catch (Throwable) {
            return null;
        }

        if (! $handler instanceof DeclaresQueue) {
            return null;
        }

        $queue = $handler->queue();

        return is_string($queue) && trim($queue) !== '' ? trim($queue) : null;
    }
}
