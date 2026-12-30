<?php

declare(strict_types=1);

namespace Padosoft\LaravelFlow\Facades;

use Illuminate\Support\Facades\Facade;
use Padosoft\LaravelFlow\FlowDefinition;
use Padosoft\LaravelFlow\FlowDefinitionBuilder;
use Padosoft\LaravelFlow\FlowEngine;
use Padosoft\LaravelFlow\FlowRun;

/**
 * Facade exposing {@see FlowEngine} as `Flow::define()` / `Flow::execute()`
 * / `Flow::dryRun()` / `Flow::dispatch()` / `Flow::resume()`
 * / `Flow::reject()` / `Flow::definitions()`.
 *
 * @method static FlowDefinitionBuilder define(string $name)
 * @method static FlowRun execute(string $name, array<string, mixed> $input, ?\Padosoft\LaravelFlow\FlowExecutionOptions $options = null)
 * @method static FlowRun dryRun(string $name, array<string, mixed> $input, ?\Padosoft\LaravelFlow\FlowExecutionOptions $options = null)
 * @method static mixed dispatch(string $name, array<string, mixed> $input, ?\Padosoft\LaravelFlow\FlowExecutionOptions $options = null)
 * @method static \Padosoft\LaravelFlow\Executor\GraphRunResult runGraph(\Padosoft\LaravelFlow\Graph\GraphDefinition $graph, array<string, mixed> $input, ?\Padosoft\LaravelFlow\FlowExecutionOptions $options = null, string $definitionName = 'graph')
 * @method static \Padosoft\LaravelFlow\Executor\GraphRunResult dryRunGraph(\Padosoft\LaravelFlow\Graph\GraphDefinition $graph, array<string, mixed> $input, ?\Padosoft\LaravelFlow\FlowExecutionOptions $options = null, string $definitionName = 'graph')
 * @method static string dispatchGraph(\Padosoft\LaravelFlow\Graph\GraphDefinition $graph, array<string, mixed> $input, ?\Padosoft\LaravelFlow\FlowExecutionOptions $options = null, string $definitionName = 'graph')
 * @method static string dispatchDefinition(int|string $definitionId, ?int $version, array<string, mixed> $input, ?\Padosoft\LaravelFlow\FlowExecutionOptions $options = null)
 * @method static \Padosoft\LaravelFlow\Executor\GraphRunResult runDefinition(int|string $definitionId, ?int $version, array<string, mixed> $input, ?\Padosoft\LaravelFlow\FlowExecutionOptions $options = null)
 * @method static \Padosoft\LaravelFlow\Executor\GraphRunResult dryRunDefinition(int|string $definitionId, ?int $version, array<string, mixed> $input, ?\Padosoft\LaravelFlow\FlowExecutionOptions $options = null)
 * @method static \Padosoft\LaravelFlow\Input\InputSchema inputSchema(int|string $definitionId, ?int $version = null)
 * @method static string|null findRunIdByIdempotencyKey(string $key)
 * @method static array<string, mixed>|null runResponse(string $runId)
 * @method static string|null waitForRun(string $runId, int $timeoutMs, int $pollMs = 200)
 * @method static FlowRun resume(string $token, array<string, mixed> $payload = [], array<string, mixed> $actor = [])
 * @method static FlowRun reject(string $token, array<string, mixed> $payload = [], array<string, mixed> $actor = [])
 * @method static FlowRun resumeFromHostGate(string $runId, string $nodeId, array<string, mixed> $payload = [], bool $approved = true)
 * @method static FlowRun resumeByHash(string $tokenHash, array<string, mixed> $payload = [], array<string, mixed> $actor = [])
 * @method static FlowRun rejectByHash(string $tokenHash, array<string, mixed> $payload = [], array<string, mixed> $actor = [])
 * @method static bool redeliverWebhook(int $outboxId)
 * @method static FlowRun cancel(string $runId, array<string, mixed> $actor = [])
 * @method static FlowRun cancelRun(string $runId, array<string, mixed> $actor = [])
 * @method static string retryRun(string $runId, ?string $fromNodeId = null, array<string, mixed> $actor = [])
 * @method static string rerunNode(string $runId, string $nodeId, array<string, mixed> $actor = [])
 * @method static FlowRun replay(string $runId, ?\Padosoft\LaravelFlow\FlowExecutionOptions $options = null)
 * @method static array<string, FlowDefinition> definitions()
 * @method static FlowDefinition definition(string $name)
 * @method static void registerDefinition(FlowDefinition $definition)
 *
 * @see FlowEngine
 *
 * @api
 */
final class Flow extends Facade
{
    protected static function getFacadeAccessor(): string
    {
        return FlowEngine::class;
    }
}
