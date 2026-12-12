<?php

declare(strict_types=1);

namespace Padosoft\LaravelFlow\Executor;

use DateTimeImmutable;
use Illuminate\Contracts\Container\Container;
use Illuminate\Contracts\Events\Dispatcher;
use Padosoft\LaravelFlow\Events\ApprovalExpired;
use Padosoft\LaravelFlow\Events\ApprovalRequested;
use Padosoft\LaravelFlow\Events\NodeFailed;
use Padosoft\LaravelFlow\Events\NodeSucceeded;
use Padosoft\LaravelFlow\Events\NodeTimedOut;
use Padosoft\LaravelFlow\Events\RunFailed;
use Padosoft\LaravelFlow\Events\RunStarted;
use Padosoft\LaravelFlow\Events\RunSucceeded;
use Padosoft\LaravelFlow\Executor\State\NodeState;
use Padosoft\LaravelFlow\Executor\State\RunState;
use Throwable;

/**
 * Emits the graph observability events ({@see RunStarted}, {@see RunSucceeded},
 * {@see RunFailed}, {@see NodeSucceeded}, {@see NodeFailed}, {@see NodeTimedOut}).
 * The dispatcher is resolved at emit time, so a host (or a test) that swaps
 * the event dispatcher after boot still receives them. Callers emit only
 * after the transition is durable.
 *
 * @internal
 */
final class GraphEvents
{
    public function __construct(private readonly Container $container) {}

    /**
     * @param  array<string, mixed>  $metadata
     */
    public function runStarted(string $runId, string $definitionName, ?int $definitionVersion, array $metadata, bool $dryRun): void
    {
        $this->dispatch(new RunStarted($runId, $definitionName, $definitionVersion, $metadata, $dryRun));
    }

    /**
     * Emits RunSucceeded or RunFailed for a terminal run state; nothing for a
     * paused run.
     *
     * @param  array<string, mixed>  $metadata
     */
    public function runFinished(
        string $runId,
        string $definitionName,
        ?int $definitionVersion,
        array $metadata,
        bool $dryRun,
        RunState $state,
        ?string $failedNodeId,
        ?string $error,
    ): void {
        if ($state === RunState::Succeeded) {
            $this->dispatch(new RunSucceeded($runId, $definitionName, $definitionVersion, $metadata, $dryRun));

            return;
        }

        if (in_array($state, [RunState::Failed, RunState::PartiallySucceeded, RunState::DeadLetter], true)) {
            $this->dispatch(new RunFailed($runId, $definitionName, $definitionVersion, $metadata, $dryRun, $failedNodeId, $error));
        }
    }

    /**
     * @param  array<string, mixed>  $metadata
     */
    public function nodeFinished(
        string $runId,
        string $nodeId,
        string $nodeType,
        array $metadata,
        NodeState $state,
        int $attempts,
        ?int $durationMs,
        ?Throwable $error,
        ?string $redactedError,
    ): void {
        $event = match ($state) {
            NodeState::Succeeded => new NodeSucceeded($runId, $nodeId, $nodeType, $metadata, $attempts, $durationMs),
            NodeState::TimedOut => new NodeTimedOut($runId, $nodeId, $nodeType, $metadata, $attempts, $durationMs, $error instanceof NodeTimeoutException ? $error->seconds : 0),
            NodeState::Failed, NodeState::InvalidInput, NodeState::DeadLetter => new NodeFailed($runId, $nodeId, $nodeType, $metadata, $attempts, $durationMs, $error !== null ? $error::class : null, $redactedError),
            default => null,
        };

        if ($event !== null) {
            $this->dispatch($event);
        }
    }

    /**
     * @param  list<array{type: string, id: string}>  $approvers
     */
    public function approvalRequested(string $runId, string $nodeId, array $approvers, ?DateTimeImmutable $expiresAt): void
    {
        $this->dispatch(new ApprovalRequested($runId, $nodeId, $approvers, $expiresAt));
    }

    public function approvalExpired(string $runId, string $nodeId): void
    {
        $this->dispatch(new ApprovalExpired($runId, $nodeId));
    }

    private function dispatch(object $event): void
    {
        /** @var Dispatcher $events */
        $events = $this->container->make(Dispatcher::class);
        $events->dispatch($event);
    }
}
