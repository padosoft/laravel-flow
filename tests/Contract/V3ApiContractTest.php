<?php

declare(strict_types=1);

namespace Padosoft\LaravelFlow\Tests\Contract;

use Padosoft\LaravelFlow\Approval\AllowTokenHolderApproverResolver;
use Padosoft\LaravelFlow\Conditions\ConditionEvaluator;
use Padosoft\LaravelFlow\Conditions\InputPathFieldResolver;
use Padosoft\LaravelFlow\Context\NullContextResolver;
use Padosoft\LaravelFlow\Contracts\ApproverResolver;
use Padosoft\LaravelFlow\Contracts\ConditionFieldResolver;
use Padosoft\LaravelFlow\Contracts\ExecutionContextResolver;
use Padosoft\LaravelFlow\Events\ApprovalExpired;
use Padosoft\LaravelFlow\Events\ApprovalRequested;
use Padosoft\LaravelFlow\Events\NodeFailed;
use Padosoft\LaravelFlow\Events\NodeSucceeded;
use Padosoft\LaravelFlow\Events\NodeTimedOut;
use Padosoft\LaravelFlow\Events\RunFailed;
use Padosoft\LaravelFlow\Events\RunStarted;
use Padosoft\LaravelFlow\Events\RunSucceeded;
use Padosoft\LaravelFlow\Exceptions\ApproverNotAllowedException;
use Padosoft\LaravelFlow\Exceptions\FlowExecutionException;
use Padosoft\LaravelFlow\Exceptions\FlowLimitExceededException;
use Padosoft\LaravelFlow\Executor\GraphRunResult;
use Padosoft\LaravelFlow\Executor\State\NodeState;
use Padosoft\LaravelFlow\FlowEngine;
use Padosoft\LaravelFlow\FlowExecutionOptions;
use Padosoft\LaravelFlow\Node\DeclaresQueue;
use Padosoft\LaravelFlow\Node\DeclaresTimeout;
use Padosoft\LaravelFlow\Node\NodeContext;
use PHPUnit\Framework\TestCase;
use ReflectionClass;
use ReflectionMethod;
use ReflectionNamedType;
use ReflectionParameter;
use ReflectionType;
use ReflectionUnionType;

/**
 * Pins the 3.0 surface the host packages (laravel-flow-connect, the
 * automations of the host app) build on — docs/automazioni/CONTRATTI-PACCHETTI.md §1.
 */
final class V3ApiContractTest extends TestCase
{
    private static function typeName(?ReflectionType $type): string
    {
        if ($type instanceof ReflectionNamedType) {
            return ($type->allowsNull() && $type->getName() !== 'mixed' && $type->getName() !== 'null' ? '?' : '').$type->getName();
        }

        if ($type instanceof ReflectionUnionType) {
            $names = array_map(static fn (ReflectionType $t): string => $t instanceof ReflectionNamedType ? $t->getName() : (string) $t, $type->getTypes());
            sort($names);

            return implode('|', $names);
        }

        return (string) $type;
    }

    public function test_v3_engine_methods_match_the_contract(): void
    {
        $expected = [
            'dispatchDefinition' => ['int|string $definitionId', '?int $version', 'array $input', '?'.FlowExecutionOptions::class.' $options = NULL', ': string'],
            'runDefinition' => ['int|string $definitionId', '?int $version', 'array $input', '?'.FlowExecutionOptions::class.' $options = NULL', ': '.GraphRunResult::class],
            'dryRunDefinition' => ['int|string $definitionId', '?int $version', 'array $input', '?'.FlowExecutionOptions::class.' $options = NULL', ': '.GraphRunResult::class],
            'retryRun' => ['string $runId', '?string $fromNodeId = NULL', 'array $actor = array (\n)', ': string'],
            'rerunNode' => ['string $runId', 'string $nodeId', 'array $actor = array (\n)', ': string'],
            'cancelRun' => ['string $runId', 'array $actor = array (\n)', ': Padosoft\LaravelFlow\FlowRun'],
            'resume' => ['string $token', 'array $payload = array (\n)', 'array $actor = array (\n)', ': Padosoft\LaravelFlow\FlowRun'],
            'reject' => ['string $token', 'array $payload = array (\n)', 'array $actor = array (\n)', ': Padosoft\LaravelFlow\FlowRun'],
        ];

        foreach ($expected as $method => $parts) {
            $reflection = new ReflectionMethod(FlowEngine::class, $method);
            $this->assertTrue($reflection->isPublic(), $method);
            $actual = array_map(static function (ReflectionParameter $p): string {
                $default = $p->isDefaultValueAvailable() ? ' = '.var_export($p->getDefaultValue(), true) : '';

                return self::typeName($p->getType()).' $'.$p->getName().$default;
            }, $reflection->getParameters());
            $actual[] = ': '.self::typeName($reflection->getReturnType());
            $parts = array_map(static fn (string $p): string => str_replace('\n', "\n", $p), $parts);

            $this->assertSame($parts, $actual, $method);
        }
    }

    public function test_v3_contracts_exist_with_exact_methods(): void
    {
        $contracts = [
            ExecutionContextResolver::class => ['capture', 'restore'],
            ApproverResolver::class => ['approversFor', 'canApprove'],
            ConditionFieldResolver::class => ['value'],
            DeclaresQueue::class => ['queue'],
            DeclaresTimeout::class => ['timeoutSeconds'],
        ];

        foreach ($contracts as $interface => $methods) {
            $reflection = new ReflectionClass($interface);
            $this->assertTrue($reflection->isInterface(), $interface);
            $this->assertStringContainsString('@api', (string) $reflection->getDocComment(), $interface);
            $names = array_map(static fn (ReflectionMethod $m): string => $m->getName(), $reflection->getMethods());
            sort($names);
            $this->assertSame($methods, $names, $interface);
        }

        $this->assertSame('array', self::typeName((new ReflectionMethod(ExecutionContextResolver::class, 'capture'))->getReturnType()));
        $this->assertSame('array', self::typeName((new ReflectionMethod(ApproverResolver::class, 'approversFor'))->getReturnType()));
        $this->assertSame('bool', self::typeName((new ReflectionMethod(ApproverResolver::class, 'canApprove'))->getReturnType()));
        $this->assertSame('mixed', self::typeName((new ReflectionMethod(ConditionFieldResolver::class, 'value'))->getReturnType()));
        $this->assertSame('?string', self::typeName((new ReflectionMethod(DeclaresQueue::class, 'queue'))->getReturnType()));
        $this->assertSame('int', self::typeName((new ReflectionMethod(DeclaresTimeout::class, 'timeoutSeconds'))->getReturnType()));

        // Defaults keep the 2.x behaviour.
        $this->assertTrue(is_subclass_of(NullContextResolver::class, ExecutionContextResolver::class));
        $this->assertTrue(is_subclass_of(AllowTokenHolderApproverResolver::class, ApproverResolver::class));
        $this->assertTrue(is_subclass_of(InputPathFieldResolver::class, ConditionFieldResolver::class));

        // Pure evaluator: static evaluate/validate, the 16 contract operators plus not_between and is_empty.
        $this->assertTrue((new ReflectionMethod(ConditionEvaluator::class, 'evaluate'))->isStatic());
        $this->assertTrue((new ReflectionMethod(ConditionEvaluator::class, 'validate'))->isStatic());
        foreach (['eq', 'neq', 'in', 'not_in', 'gt', 'gte', 'lt', 'lte', 'between', 'contains', 'starts_with', 'before', 'after', 'within_days', 'is_true', 'is_false', 'not_between', 'is_empty'] as $operator) {
            $this->assertContains($operator, ConditionEvaluator::OPERATORS);
        }

        $this->assertSame('timed_out', NodeState::TimedOut->value);
        $this->assertTrue(is_subclass_of(ApproverNotAllowedException::class, FlowExecutionException::class));
        $this->assertTrue(is_subclass_of(FlowLimitExceededException::class, FlowExecutionException::class));
    }

    public function test_execution_options_v3_properties(): void
    {
        $options = new ReflectionClass(FlowExecutionOptions::class);

        foreach (['maxSteps' => '?int', 'maxFanOut' => '?int', 'metadata' => 'array', 'queue' => '?string'] as $name => $type) {
            $this->assertTrue($options->hasProperty($name), $name);
            $this->assertTrue($options->getProperty($name)->isPublic(), $name);
            $this->assertSame($type, self::typeName($options->getProperty($name)->getType()), $name);
        }

        $context = new ReflectionClass(NodeContext::class);

        foreach (['runInput' => 'array', 'executionContext' => 'array', 'metadata' => 'array', 'idempotencyKey' => 'string'] as $name => $type) {
            $this->assertTrue($context->hasProperty($name), $name);
            $this->assertSame($type, self::typeName($context->getProperty($name)->getType()), $name);
        }
    }

    public function test_v3_events_exist_and_carry_metadata(): void
    {
        foreach ([RunStarted::class, RunSucceeded::class, RunFailed::class, NodeSucceeded::class, NodeFailed::class, NodeTimedOut::class] as $event) {
            $reflection = new ReflectionClass($event);
            $this->assertTrue($reflection->isFinal() && $reflection->isReadOnly(), $event);
            $this->assertStringContainsString('@api', (string) $reflection->getDocComment(), $event);
            $this->assertTrue($reflection->hasProperty('runId'), $event);
            $this->assertTrue($reflection->hasProperty('metadata'), $event);
        }

        $requested = array_map(static fn (ReflectionParameter $p): string => $p->getName(), (new ReflectionMethod(ApprovalRequested::class, '__construct'))->getParameters());
        $this->assertSame(['runId', 'nodeId', 'approvers', 'expiresAt'], $requested);
        $expired = array_map(static fn (ReflectionParameter $p): string => $p->getName(), (new ReflectionMethod(ApprovalExpired::class, '__construct'))->getParameters());
        $this->assertSame(['runId', 'nodeId'], $expired);
    }
}
