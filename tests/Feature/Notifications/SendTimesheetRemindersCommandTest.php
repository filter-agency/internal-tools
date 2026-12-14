<?php

use App\Models\Project;
use App\Models\Task;
use App\Models\TimeEntry;
use App\Models\User;
use App\Notifications\MidWeekTimesheetNudge;
use App\Notifications\MonthlyTimesheetOverdue;
use App\Notifications\WeeklyTimesheetOverdue;
use App\Settings\NotificationSettings;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Notification;

uses(RefreshDatabase::class);

beforeEach(function () {
    NotificationSettings::setEmailEnabled(true);
    NotificationSettings::setSlackEnabled(true);
});

function reminderEntry(User $user, string $date, float $hours): void
{
    $projectId = Project::query()->value('id') ?? Project::factory()->create()->id;
    $taskId = Task::query()->value('id') ?? Task::factory()->create()->id;

    TimeEntry::create([
        'user_id' => $user->id,
        'project_id' => $projectId,
        'task_id' => $taskId,
        'spent_on' => $date,
        'hours' => $hours,
        'is_running' => false,
        'is_billable' => true,
        'billable_rate_snapshot' => 80,
        'billable_amount' => 80 * $hours,
    ]);
}

test('monthly-overdue dispatches for users below pro-rata target last month', function () {
    Notification::fake();
    Carbon::setTestNow('2026-05-01 09:30:00');

    $under = User::factory()->create();
    $over = User::factory()->create();

    foreach (range(0, 19) as $i) {
        $date = Carbon::parse('2026-04-01')->addDays($i)->toDateString();
        reminderEntry($under, $date, 4);
        reminderEntry($over, $date, 9);
    }

    $this->artisan('timesheets:send-reminders', ['--type' => 'monthly-overdue'])->assertSuccessful();

    Notification::assertSentTo($under, MonthlyTimesheetOverdue::class);
    Notification::assertNotSentTo($over, MonthlyTimesheetOverdue::class);
});

test('dry-run lists recipients but sends nothing', function () {
    Notification::fake();
    Carbon::setTestNow('2026-05-07 09:30:00');

    $behind = User::factory()->create(['name' => 'Behind']);
    reminderEntry($behind, '2026-05-04', 5);
    reminderEntry($behind, '2026-05-05', 5);
    reminderEntry($behind, '2026-05-06', 5);

    $this->artisan('timesheets:send-reminders', ['--type' => 'mid-week', '--dry-run' => true])
        ->assertSuccessful()
        ->expectsOutputToContain('Behind');

    Notification::assertNothingSent();
});

/**
 * Logs $count entries of $minutes each, spread evenly across the given dates.
 *
 * @param  array<int, string>  $dates
 */
function reminderMinuteEntries(User $user, array $dates, int $count, int $minutes): void
{
    foreach (range(0, $count - 1) as $i) {
        reminderEntry($user, $dates[$i % count($dates)], $minutes / 60);
    }
}

test('mid-week does not nudge users whose minute entries exactly meet the checkpoint', function () {
    Notification::fake();
    Carbon::setTestNow('2026-12-10 13:00:00');

    // 72 × 20 min = 24h exactly, but 72 × 0.333333h sums to 23.999976h.
    $user = User::factory()->create(['weekly_capacity_hours' => 40]);
    reminderMinuteEntries($user, ['2026-12-07', '2026-12-08', '2026-12-09'], 72, 20);

    $this->artisan('timesheets:send-reminders', ['--type' => 'mid-week'])->assertSuccessful();

    Notification::assertNotSentTo($user, MidWeekTimesheetNudge::class);
});

test('mid-week does not nudge part-time users who meet their checkpoint', function () {
    Notification::fake();
    Carbon::setTestNow('2026-12-10 13:00:00');

    // A 20h week over three days used to give a 20.01h checkpoint (6.67h × 3).
    $user = User::factory()->create(['weekly_capacity_hours' => 20, 'schedule_work_days' => [1, 2, 3]]);
    reminderMinuteEntries($user, ['2026-12-07', '2026-12-08', '2026-12-09'], 3, 400);

    $this->artisan('timesheets:send-reminders', ['--type' => 'mid-week'])->assertSuccessful();

    Notification::assertNotSentTo($user, MidWeekTimesheetNudge::class);
});

test('weekly-overdue only chases shortfalls of at least 0.1 hours', function (int $minutesShort, bool $chased) {
    Notification::fake();
    Carbon::setTestNow('2026-12-14 09:30:00');

    // 51 × 50 min = 42.5h exactly, but 51 × 0.833333h sums to 42.499983h.
    $user = User::factory()->create(['weekly_capacity_hours' => 42.5]);
    $dates = ['2026-12-07', '2026-12-08', '2026-12-09', '2026-12-10', '2026-12-11'];
    reminderMinuteEntries($user, $dates, 50, 50);
    reminderEntry($user, '2026-12-11', (50 - $minutesShort) / 60);

    $this->artisan('timesheets:send-reminders', ['--type' => 'weekly-overdue'])->assertSuccessful();

    $chased
        ? Notification::assertSentTo($user, WeeklyTimesheetOverdue::class)
        : Notification::assertNotSentTo($user, WeeklyTimesheetOverdue::class);
})->with([
    'target met' => [0, false],
    '5 minutes short' => [5, false],
    '6 minutes short' => [6, true],
]);

test('monthly-overdue does not chase users whose minute entries meet the monthly target', function () {
    Notification::fake();
    Carbon::setTestNow('2027-01-01 09:30:00');

    // December 2026 has 23 weekdays: 23 × 8h = 184h = 552 × 20 min.
    $user = User::factory()->create(['weekly_capacity_hours' => 40]);
    $weekdays = [];
    for ($day = Carbon::parse('2026-12-01'); $day->month === 12; $day->addDay()) {
        if ($day->isWeekday()) {
            $weekdays[] = $day->toDateString();
        }
    }
    reminderMinuteEntries($user, $weekdays, 552, 20);

    $this->artisan('timesheets:send-reminders', ['--type' => 'monthly-overdue'])->assertSuccessful();

    Notification::assertNotSentTo($user, MonthlyTimesheetOverdue::class);
});
