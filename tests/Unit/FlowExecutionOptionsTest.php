<?php

declare(strict_types=1);

namespace Padosoft\LaravelFlow\Tests\Unit;

use Padosoft\LaravelFlow\Exceptions\FlowInputException;
use Padosoft\LaravelFlow\FlowExecutionOptions;
use PHPUnit\Framework\TestCase;

final class FlowExecutionOptionsTest extends TestCase
{
    public function test_normalizes_trimmed_and_blank_identifiers(): void
    {
        $options = FlowExecutionOptions::make(
            correlationId: '  corr-123  ',
            idempotencyKey: "\tidentity-123\n",
            replayedFromRunId: ' replay-123 ',
            subject: '  user:42  ',
        );

        $blankOptions = FlowExecutionOptions::make(
            correlationId: '   ',
            idempotencyKey: "\t\n",
            replayedFromRunId: ' ',
            subject: "\t ",
        );

        $this->assertSame('corr-123', $options->correlationId);
        $this->assertSame('identity-123', $options->idempotencyKey);
        $this->assertSame('replay-123', $options->replayedFromRunId);
        $this->assertSame('user:42', $options->subject);
        $this->assertNull($blankOptions->correlationId);
        $this->assertNull($blankOptions->idempotencyKey);
        $this->assertNull($blankOptions->replayedFromRunId);
        $this->assertNull($blankOptions->subject);
    }

    public function test_accepts_multibyte_identifiers_up_to_schema_character_limit(): void
    {
        $identifier = str_repeat("\u{00E9}", FlowExecutionOptions::MAX_IDENTIFIER_LENGTH);
        $runId = str_repeat("\u{00E9}", FlowExecutionOptions::MAX_RUN_ID_LENGTH);

        $options = FlowExecutionOptions::make(
            correlationId: $identifier,
            idempotencyKey: $identifier,
            replayedFromRunId: $runId,
        );

        $this->assertSame($identifier, $options->correlationId);
        $this->assertSame($identifier, $options->idempotencyKey);
        $this->assertSame($runId, $options->replayedFromRunId);
    }

    public function test_rejects_oversized_correlation_id(): void
    {
        $this->expectException(FlowInputException::class);
        $this->expectExceptionMessage('Flow execution correlation id may not exceed 255 characters.');

        FlowExecutionOptions::make(correlationId: str_repeat('c', FlowExecutionOptions::MAX_IDENTIFIER_LENGTH + 1));
    }

    public function test_rejects_oversized_idempotency_key(): void
    {
        $this->expectException(FlowInputException::class);
        $this->expectExceptionMessage('Flow execution idempotency key may not exceed 255 characters.');

        FlowExecutionOptions::make(idempotencyKey: str_repeat('i', FlowExecutionOptions::MAX_IDENTIFIER_LENGTH + 1));
    }

    public function test_rejects_oversized_replayed_from_run_id(): void
    {
        $this->expectException(FlowInputException::class);
        $this->expectExceptionMessage('Flow execution replayed-from run id may not exceed 36 characters.');

        FlowExecutionOptions::make(replayedFromRunId: str_repeat('r', FlowExecutionOptions::MAX_RUN_ID_LENGTH + 1));
    }

    public function test_rejects_oversized_subject(): void
    {
        $this->expectException(FlowInputException::class);
        $this->expectExceptionMessage('Flow execution subject may not exceed 255 characters.');

        FlowExecutionOptions::make(subject: str_repeat('s', FlowExecutionOptions::MAX_IDENTIFIER_LENGTH + 1));
    }

    public function test_v3_fields_are_exposed_and_validated(): void
    {
        $o = FlowExecutionOptions::make(maxSteps: 50, maxFanOut: 200, metadata: ['automazione_id' => 7], queue: 'automazioni-azioni');

        $this->assertSame(50, $o->maxSteps);
        $this->assertSame(200, $o->maxFanOut);
        $this->assertSame(['automazione_id' => 7], $o->metadata);
        $this->assertSame('automazioni-azioni', $o->queue);
    }

    public function test_v3_fields_default_to_null_and_empty(): void
    {
        $o = new FlowExecutionOptions;

        $this->assertNull($o->maxSteps);
        $this->assertNull($o->maxFanOut);
        $this->assertSame([], $o->metadata);
        $this->assertNull($o->queue);
    }

    public function test_non_positive_limits_are_rejected(): void
    {
        $this->expectException(FlowInputException::class);

        FlowExecutionOptions::make(maxSteps: 0);
    }

    public function test_non_positive_fan_out_is_rejected(): void
    {
        $this->expectException(FlowInputException::class);

        FlowExecutionOptions::make(maxFanOut: -1);
    }

    public function test_metadata_must_be_json_encodable(): void
    {
        $this->expectException(FlowInputException::class);

        FlowExecutionOptions::make(metadata: ['bad' => "\xB1\x31"]);
    }

    public function test_metadata_rejects_objects(): void
    {
        $this->expectException(FlowInputException::class);

        FlowExecutionOptions::make(metadata: ['obj' => new \stdClass]);
    }

    public function test_blank_queue_normalizes_to_null(): void
    {
        $this->assertNull(FlowExecutionOptions::make(queue: '   ')->queue);
        $this->assertSame('q', FlowExecutionOptions::make(queue: ' q ')->queue);
    }

    public function test_timezone_is_normalized_validated_and_kept_by_limit_defaults(): void
    {
        $this->assertNull((new FlowExecutionOptions)->timezone);
        $this->assertNull(FlowExecutionOptions::make(timezone: '  ')->timezone);

        $options = FlowExecutionOptions::make(queue: 'q', timezone: ' Europe/Rome ');
        $this->assertSame('Europe/Rome', $options->timezone);
        $this->assertSame('Europe/Rome', $options->withLimitDefaults(10, 5)->timezone);
        $this->assertSame('q', $options->withLimitDefaults(10, 5)->queue);
    }

    public function test_invalid_timezone_is_refused(): void
    {
        $this->expectException(FlowInputException::class);

        FlowExecutionOptions::make(timezone: 'Mars/Olympus');
    }
}
