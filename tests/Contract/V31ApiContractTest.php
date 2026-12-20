<?php

declare(strict_types=1);

namespace Padosoft\LaravelFlow\Tests\Contract;

use Padosoft\LaravelFlow\Exceptions\FlowInputException;
use Padosoft\LaravelFlow\Exceptions\InputSchemaViolationException;
use Padosoft\LaravelFlow\Executor\GraphRunner;
use Padosoft\LaravelFlow\Executor\GraphRunResult;
use Padosoft\LaravelFlow\Executor\Nodes\RespondNode;
use Padosoft\LaravelFlow\FlowEngine;
use Padosoft\LaravelFlow\FlowExecutionOptions;
use Padosoft\LaravelFlow\Input\InputSchema;
use Padosoft\LaravelFlow\Node\Attributes\FlowNode;
use Padosoft\LaravelFlow\Node\ProducesRunResponse;
use PHPUnit\Framework\TestCase;
use ReflectionClass;
use ReflectionMethod;
use ReflectionNamedType;
use ReflectionParameter;

/**
 * Pins the 3.1 surface (procedures launched on request and on a schedule):
 * input schema, idempotent dispatch, dry-run effects and the run response.
 * Everything is additive: the 3.0 signatures stay pinned by V3ApiContractTest.
 */
final class V31ApiContractTest extends TestCase
{
    /**
     * @return list<string>
     */
    private static function signature(string $class, string $method): array
    {
        $reflection = new ReflectionMethod($class, $method);
        $parts = array_map(static function (ReflectionParameter $p): string {
            $type = $p->getType();
            $name = $type instanceof ReflectionNamedType
                ? ($type->allowsNull() && $type->getName() !== 'mixed' ? '?' : '').$type->getName()
                : (string) $type;
            $default = $p->isDefaultValueAvailable() ? ' = '.var_export($p->getDefaultValue(), true) : '';

            return $name.' $'.$p->getName().$default;
        }, $reflection->getParameters());
        $return = $reflection->getReturnType();
        $parts[] = ': '.($return instanceof ReflectionNamedType ? ($return->allowsNull() && $return->getName() !== 'mixed' ? '?' : '').$return->getName() : (string) $return);

        return $parts;
    }

    public function test_engine_methods(): void
    {
        $this->assertSame(['string|int $definitionId', '?int $version = NULL', ': '.InputSchema::class], self::signature(FlowEngine::class, 'inputSchema'));
        $this->assertSame(['string $key', ': ?string'], self::signature(FlowEngine::class, 'findRunIdByIdempotencyKey'));
        $this->assertSame(['string $runId', ': ?array'], self::signature(FlowEngine::class, 'runResponse'));
        $this->assertSame(['string $runId', 'int $timeoutMs', 'int $pollMs = 200', ': ?string'], self::signature(FlowEngine::class, 'waitForRun'));
    }

    public function test_input_schema_surface(): void
    {
        $class = new ReflectionClass(InputSchema::class);
        $this->assertTrue($class->isFinal() && $class->isReadOnly());
        $this->assertStringContainsString('@api', (string) $class->getDocComment());

        $this->assertSame(['array $schema', ': '.InputSchema::class], self::signature(InputSchema::class, 'fromArray'));
        $this->assertSame([': '.InputSchema::class], self::signature(InputSchema::class, 'empty'));
        $this->assertSame(['array $schema', ': array'], self::signature(InputSchema::class, 'errorsFor'));
        $this->assertSame([': bool'], self::signature(InputSchema::class, 'isEmpty'));
        $this->assertSame([': array'], self::signature(InputSchema::class, 'fields'));
        $this->assertSame([': string'], self::signature(InputSchema::class, 'path'));
        $this->assertSame([': array'], self::signature(InputSchema::class, 'toArray'));
        $this->assertSame(['array $values', '?DateTimeZone $tz = NULL', '?DateTimeImmutable $now = NULL', ': array'], self::signature(InputSchema::class, 'validate'));
        $this->assertSame(['array $input', '?DateTimeZone $tz = NULL', '?DateTimeImmutable $now = NULL', ': array'], self::signature(InputSchema::class, 'applyTo'));
        $this->assertSame(['string', 'integer', 'number', 'boolean', 'date', 'date_range', 'month', 'enum', 'ref'], InputSchema::TYPES);
        $this->assertSame(['today', 'yesterday', 'tomorrow', 'current_month', 'previous_month', 'next_month', 'current_week', 'previous_week', 'last_7_days', 'last_30_days'], InputSchema::RELATIVE_TOKENS);
        $this->assertSame(30, InputSchema::MAX_FIELDS);

        $exception = new ReflectionClass(InputSchemaViolationException::class);
        $this->assertTrue($exception->isSubclassOf(FlowInputException::class));
        $this->assertStringContainsString('@api', (string) $exception->getDocComment());
        $this->assertSame([': array'], self::signature(InputSchemaViolationException::class, 'errors'));
        $this->assertSame(
            ['required', 'type', 'format', 'enum', 'min', 'max', 'max_length', 'range'],
            [InputSchemaViolationException::REQUIRED, InputSchemaViolationException::TYPE, InputSchemaViolationException::FORMAT, InputSchemaViolationException::ENUM, InputSchemaViolationException::MIN, InputSchemaViolationException::MAX, InputSchemaViolationException::MAX_LENGTH, InputSchemaViolationException::RANGE],
        );
    }

    public function test_options_graph_result_and_runner_are_extended_at_the_end(): void
    {
        $options = (new ReflectionMethod(FlowExecutionOptions::class, '__construct'))->getParameters();
        $this->assertSame('timezone', end($options)->getName());
        $make = (new ReflectionMethod(FlowExecutionOptions::class, 'make'))->getParameters();
        $this->assertSame('timezone', end($make)->getName());

        $result = array_map(static fn (ReflectionParameter $p): string => $p->getName(), (new ReflectionMethod(GraphRunResult::class, '__construct'))->getParameters());
        $this->assertSame(['runId', 'state', 'nodeStates', 'nodeOutputs', 'errors', 'approvalTokens', 'nodeTypes', 'response'], $result);
        $this->assertSame([': array'], self::signature(GraphRunResult::class, 'effects'));

        $runner = (new ReflectionMethod(GraphRunner::class, '__construct'))->getParameters();
        $this->assertSame('registry', end($runner)->getName());
        $this->assertTrue(end($runner)->isDefaultValueAvailable());
    }

    public function test_respond_node_and_marker(): void
    {
        $marker = new ReflectionClass(ProducesRunResponse::class);
        $this->assertTrue($marker->isInterface());
        $this->assertSame([], $marker->getMethods());
        $this->assertStringContainsString('@api', (string) $marker->getDocComment());

        $node = new ReflectionClass(RespondNode::class);
        $this->assertTrue($node->implementsInterface(ProducesRunResponse::class));
        $this->assertStringContainsString('@api', (string) $node->getDocComment());
        $attribute = $node->getAttributes(FlowNode::class)[0]->newInstance();
        $this->assertSame('flow.respond', $attribute->type);
        $this->assertSame('flow', $attribute->category);
        $this->assertSame('Respond', $attribute->name);
        $this->assertSame([4000, 8, 50, 200, 10], [RespondNode::MAX_TEXT_LENGTH, RespondNode::MAX_COLUMNS, RespondNode::MAX_ROWS, RespondNode::MAX_CELL_LENGTH, RespondNode::MAX_ATTACHMENTS]);
    }
}
