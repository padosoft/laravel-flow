<?php

declare(strict_types=1);

namespace Padosoft\LaravelFlow;

use Padosoft\LaravelFlow\Exceptions\FlowInputException;

/**
 * @api
 */
final readonly class FlowExecutionOptions
{
    public const MAX_IDENTIFIER_LENGTH = 255;

    public const MAX_RUN_ID_LENGTH = 36;

    public ?string $correlationId;

    public ?string $idempotencyKey;

    public ?string $replayedFromRunId;

    /**
     * The subject the run acts FOR (e.g. an IAM SubjectRef string like "user:42").
     * Set it when a run is started on behalf of a user — an agent-initiated run,
     * a delegated tool call — so downstream nodes (and audit) know who the work
     * is for WITHOUT smuggling identity through the run input (flow_runs.input
     * is persisted unredacted: never put tokens or identity there).
     */
    public ?string $subject;

    /**
     * Upper bound on the number of nodes the run may execute
     * ({@see Exceptions\FlowLimitExceededException}); null = config default.
     */
    public ?int $maxSteps;

    /**
     * Upper bound on the items a single foreach/map node may fan out to;
     * null = config default.
     */
    public ?int $maxFanOut;

    /**
     * Host metadata stored on `flow_runs.metadata` and carried by events and
     * node contexts (e.g. `['automazione_id' => 7]`). Scalars, null and nested
     * arrays only; it must be JSON-encodable.
     *
     * @var array<string, scalar|array<mixed>|null>
     */
    public array $metadata;

    /** Queue the run's jobs are pushed on; null = `executor.queue`. */
    public ?string $queue;

    /**
     * Time zone (IANA identifier, e.g. `Europe/Rome`) the run input is read
     * in: relative defaults of the definition's input schema (`today`,
     * `previous_month`, ...) resolve against "now" in this zone. null = UTC.
     */
    public ?string $timezone;

    /**
     * @param  array<string, scalar|array<mixed>|null>  $metadata
     */
    public function __construct(
        ?string $correlationId = null,
        ?string $idempotencyKey = null,
        ?string $replayedFromRunId = null,
        ?string $subject = null,
        ?int $maxSteps = null,
        ?int $maxFanOut = null,
        array $metadata = [],
        ?string $queue = null,
        ?string $timezone = null,
    ) {
        $this->correlationId = $this->normalize($correlationId, 'correlation id');
        $this->idempotencyKey = $this->normalize($idempotencyKey, 'idempotency key');
        $this->replayedFromRunId = $this->normalize(
            $replayedFromRunId,
            'replayed-from run id',
            self::MAX_RUN_ID_LENGTH,
        );
        $this->subject = $this->normalize($subject, 'subject');
        $this->maxSteps = $this->positive($maxSteps, 'max steps');
        $this->maxFanOut = $this->positive($maxFanOut, 'max fan-out');
        $this->metadata = $this->validMetadata($metadata);
        $this->queue = $this->normalize($queue, 'queue');
        $this->timezone = $this->validTimezone($this->normalize($timezone, 'timezone'));
    }

    /**
     * @param  array<string, scalar|array<mixed>|null>  $metadata
     */
    public static function make(
        ?string $correlationId = null,
        ?string $idempotencyKey = null,
        ?string $replayedFromRunId = null,
        ?string $subject = null,
        ?int $maxSteps = null,
        ?int $maxFanOut = null,
        array $metadata = [],
        ?string $queue = null,
        ?string $timezone = null,
    ): self {
        return new self($correlationId, $idempotencyKey, $replayedFromRunId, $subject, $maxSteps, $maxFanOut, $metadata, $queue, $timezone);
    }

    /**
     * A copy whose unset limits take the given defaults (explicit values win).
     */
    public function withLimitDefaults(?int $maxSteps, ?int $maxFanOut): self
    {
        return new self(
            $this->correlationId,
            $this->idempotencyKey,
            $this->replayedFromRunId,
            $this->subject,
            $this->maxSteps ?? $maxSteps,
            $this->maxFanOut ?? $maxFanOut,
            $this->metadata,
            $this->queue,
            $this->timezone,
        );
    }

    /**
     * The limits as persisted on `flow_runs.limits`, or null when none is set.
     *
     * @return array{max_steps: int|null, max_fan_out: int|null}|null
     */
    public function limits(): ?array
    {
        if ($this->maxSteps === null && $this->maxFanOut === null) {
            return null;
        }

        return ['max_steps' => $this->maxSteps, 'max_fan_out' => $this->maxFanOut];
    }

    private function validTimezone(?string $timezone): ?string
    {
        if ($timezone === null) {
            return null;
        }

        try {
            new \DateTimeZone($timezone);
        } catch (\Exception) {
            throw new FlowInputException('Flow execution timezone must be a valid time zone identifier.');
        }

        return $timezone;
    }

    private function positive(?int $value, string $field): ?int
    {
        if ($value !== null && $value < 1) {
            throw new FlowInputException(sprintf('Flow execution %s must be at least 1, %d given.', $field, $value));
        }

        return $value;
    }

    /**
     * @param  array<mixed>  $metadata
     * @return array<string, scalar|array<mixed>|null>
     */
    private function validMetadata(array $metadata): array
    {
        $this->assertPlainData($metadata);

        try {
            json_encode($metadata, JSON_THROW_ON_ERROR);
        } catch (\JsonException $e) {
            throw new FlowInputException('Flow execution metadata must be JSON-encodable: '.$e->getMessage(), 0, $e);
        }

        /** @var array<string, scalar|array<mixed>|null> $metadata */
        return $metadata;
    }

    /**
     * @param  array<mixed>  $value
     */
    private function assertPlainData(array $value): void
    {
        foreach ($value as $key => $item) {
            if (is_array($item)) {
                $this->assertPlainData($item);

                continue;
            }

            if ($item !== null && ! is_scalar($item)) {
                throw new FlowInputException(sprintf(
                    'Flow execution metadata [%s] must be a scalar, null or array; %s given.',
                    (string) $key,
                    get_debug_type($item),
                ));
            }
        }
    }

    private function normalize(?string $value, string $field, int $maxLength = self::MAX_IDENTIFIER_LENGTH): ?string
    {
        if ($value === null) {
            return null;
        }

        $value = trim($value);

        if ($value === '') {
            return null;
        }

        if ($this->characterLength($value) > $maxLength) {
            throw new FlowInputException(sprintf(
                'Flow execution %s may not exceed %d characters.',
                $field,
                $maxLength,
            ));
        }

        return $value;
    }

    private function characterLength(string $value): int
    {
        if (function_exists('mb_strlen')) {
            return mb_strlen($value, 'UTF-8');
        }

        $characters = preg_match_all('/./us', $value);

        return $characters === false ? strlen($value) : $characters;
    }
}
