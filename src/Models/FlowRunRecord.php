<?php

declare(strict_types=1);

namespace Padosoft\LaravelFlow\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Padosoft\LaravelFlow\FlowRun;

/**
 * @property string $id
 * @property string $definition_name
 * @property string $status
 * @property bool $dry_run
 * @property array<string, mixed>|null $input
 * @property array<string, mixed>|null $graph
 * @property array<string, mixed>|null $output
 * @property array<string, mixed>|null $business_impact
 * @property string|null $failed_step
 * @property bool $compensated
 * @property string|null $compensation_status
 * @property string|null $correlation_id
 * @property string|null $subject
 * @property string|null $idempotency_key
 * @property string|null $replayed_from_run_id
 * @property int|null $definition_version
 * @property string|null $definition_checksum
 * @property string|null $engine
 * @property int|null $nodes_total
 * @property int|null $nodes_completed
 * @property int|null $nodes_failed
 * @property int|null $duration_ms
 * @property \DateTimeInterface|null $started_at
 * @property \DateTimeInterface|null $finished_at
 * @property array<string, mixed>|null $metadata
 * @property array<string, mixed>|null $execution_context
 * @property array{max_steps: int|null, max_fan_out: int|null}|null $limits
 * @property string|null $queue
 * @property string|null $root_run_id
 *
 * @internal
 */
final class FlowRunRecord extends Model
{
    protected $table = 'flow_runs';

    protected $keyType = 'string';

    public $incrementing = false;

    /**
     * @var list<string>
     */
    protected $guarded = [];

    /**
     * @var array<string, string>
     */
    protected $casts = [
        'business_impact' => 'array',
        'compensated' => 'boolean',
        'created_at' => 'immutable_datetime',
        'definition_version' => 'integer',
        'duration_ms' => 'integer',
        'dry_run' => 'boolean',
        'execution_context' => 'array',
        'finished_at' => 'immutable_datetime',
        'graph' => 'array',
        'input' => 'array',
        'limits' => 'array',
        'metadata' => 'array',
        'nodes_completed' => 'integer',
        'nodes_failed' => 'integer',
        'nodes_total' => 'integer',
        'output' => 'array',
        'started_at' => 'immutable_datetime',
        'updated_at' => 'immutable_datetime',
    ];

    /**
     * @return HasMany<FlowRunNodeRecord, $this>
     */
    public function runNodes(): HasMany
    {
        return $this->hasMany(FlowRunNodeRecord::class, 'run_id', 'id');
    }

    public static function pendingStatus(): string
    {
        return FlowRun::STATUS_PENDING;
    }
}
