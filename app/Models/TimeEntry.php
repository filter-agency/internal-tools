<?php

namespace App\Models;

use App\Casts\Decimal;
use App\Domain\TimeTracking\MonthLockGuard;
use Brick\Math\BigDecimal;
use Brick\Math\RoundingMode;
use Database\Factories\TimeEntryFactory;
use Illuminate\Database\Eloquent\Casts\Attribute;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Carbon;

/**
 * @property int $id
 * @property int $user_id
 * @property int $project_id
 * @property int $task_id
 * @property Carbon $spent_on
 * @property float $hours Derived from minutes, to 6 decimal places.
 * @property int $minutes Source of truth for the entry's duration.
 * @property string|null $notes
 * @property bool $is_running
 * @property Carbon|null $timer_started_at
 * @property bool $is_billable
 * @property float|null $billable_rate_snapshot
 * @property float $billable_amount
 * @property Carbon|null $invoiced_at
 * @property string|null $external_reference
 * @property string|null $asana_task_gid
 * @property Carbon|null $asana_synced_at
 * @property string|null $asana_sync_error
 * @property string|null $asana_sync_error_code
 * @property User $user
 * @property Project $project
 * @property Task $task
 * @property ?AsanaTask $asanaTask
 */
class TimeEntry extends Model
{
    public const ASANA_SYNC_ERROR_ACTOR_UNAVAILABLE = 'actor_unavailable';

    /** @use HasFactory<TimeEntryFactory> */
    use HasFactory;

    protected $fillable = [
        'user_id', 'project_id', 'task_id', 'spent_on', 'hours', 'minutes', 'notes',
        'is_running', 'timer_started_at', 'is_billable', 'billable_rate_snapshot',
        'billable_amount', 'invoiced_at', 'external_reference',
        'asana_task_gid', 'asana_synced_at', 'asana_sync_error', 'asana_sync_error_code',
    ];

    /** @param array<string, mixed> $options */
    public function save(array $options = []): bool
    {
        return app(MonthLockGuard::class)->withEntryWrite($this, fn () => parent::save($options));
    }

    public function delete(): ?bool
    {
        return app(MonthLockGuard::class)->withEntryWrite($this, fn () => parent::delete());
    }

    protected function casts(): array
    {
        return [
            'spent_on' => 'date',
            'hours' => Decimal::class.':6',
            'minutes' => 'integer',
            'is_running' => 'boolean',
            'timer_started_at' => 'datetime',
            'is_billable' => 'boolean',
            'billable_rate_snapshot' => Decimal::class.':2',
            'billable_amount' => Decimal::class.':2',
            'invoiced_at' => 'datetime',
            'asana_synced_at' => 'datetime',
        ];
    }

    /**
     * Hours as stored for whole minutes: 5 → "0.083333".
     */
    public static function hoursFromMinutes(int $minutes): string
    {
        return (string) BigDecimal::of($minutes)->dividedBy(60, 6, RoundingMode::HALF_UP);
    }

    /**
     * Hours rounded to the nearest whole minute, as they will be stored.
     */
    public static function normalizeHours(float $hours): float
    {
        return (float) self::hoursFromMinutes((int) round($hours * 60));
    }

    /**
     * Setting hours rounds to the nearest whole minute and keeps both
     * columns in step, so existing callers can keep writing hours.
     *
     * @return Attribute<never, mixed>
     */
    protected function hours(): Attribute
    {
        return Attribute::make(set: function (mixed $value): array {
            $minutes = (int) round((float) $value * 60);

            return ['minutes' => $minutes, 'hours' => self::hoursFromMinutes($minutes)];
        });
    }

    /** @return Attribute<never, mixed> */
    protected function minutes(): Attribute
    {
        return Attribute::make(set: fn (mixed $value): array => [
            'minutes' => (int) $value,
            'hours' => self::hoursFromMinutes((int) $value),
        ]);
    }

    /** @return BelongsTo<User, $this> */
    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    /** @return BelongsTo<Project, $this> */
    public function project(): BelongsTo
    {
        return $this->belongsTo(Project::class);
    }

    /** @return BelongsTo<Task, $this> */
    public function task(): BelongsTo
    {
        return $this->belongsTo(Task::class);
    }

    /** @return BelongsTo<AsanaTask, $this> */
    public function asanaTask(): BelongsTo
    {
        return $this->belongsTo(AsanaTask::class, 'asana_task_gid', 'gid');
    }
}
