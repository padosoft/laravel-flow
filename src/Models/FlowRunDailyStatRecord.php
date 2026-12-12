<?php

declare(strict_types=1);

namespace Padosoft\LaravelFlow\Models;

use Illuminate\Database\Eloquent\Model;

/**
 * Daily outcome counts of pruned runs, per definition (and pinned version
 * row). Written by `flow:prune`; read by hosts for long-term statistics.
 *
 * @property int $id
 * @property string $definition_name
 * @property int $definition_id
 * @property \DateTimeInterface $date
 * @property int $succeeded
 * @property int $failed
 * @property int $cancelled
 * @property \DateTimeInterface|null $created_at
 * @property \DateTimeInterface|null $updated_at
 *
 * The table is the contract (hosts may query flow_run_daily_stats); the model is not.
 *
 * @internal
 */
final class FlowRunDailyStatRecord extends Model
{
    protected $table = 'flow_run_daily_stats';

    /**
     * @var list<string>
     */
    protected $guarded = [];

    /**
     * @var array<string, string>
     */
    protected $casts = [
        'definition_id' => 'integer',
        'date' => 'immutable_date',
        'succeeded' => 'integer',
        'failed' => 'integer',
        'cancelled' => 'integer',
        'created_at' => 'immutable_datetime',
        'updated_at' => 'immutable_datetime',
    ];
}
