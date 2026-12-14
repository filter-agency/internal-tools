<?php

namespace App\Services;

use App\Domain\Schedule\ScheduleAvailabilityService;
use App\Models\TimeEntry;
use App\Models\User;
use Carbon\CarbonImmutable;
use Carbon\CarbonInterface;
use Illuminate\Support\Collection;

class TimesheetCompletionService
{
    /**
     * Shortfalls below this are not chased. The emails show hours to one
     * decimal place, so anything smaller would read as "0.0 hours short".
     */
    public const MIN_SHORTFALL_MINUTES = 6;

    public function __construct(private readonly ScheduleAvailabilityService $scheduleAvailability) {}

    public function weeklyTarget(User $user): float
    {
        return $user->effectiveWeeklyTarget();
    }

    public function weeklyHoursLogged(User $user, CarbonInterface $weekStart): float
    {
        $start = CarbonImmutable::instance($weekStart)->startOfDay();
        $end = $start->addDays(6);

        return $this->minutesToHours((int) TimeEntry::query()
            ->where('user_id', $user->id)
            ->whereBetween('spent_on', [$start->startOfDay(), $end->endOfDay()])
            ->sum('minutes'));
    }

    public function monthlyTarget(User $user, CarbonInterface $monthStart): float
    {
        $start = CarbonImmutable::instance($monthStart)->startOfMonth();

        return $this->scheduleAvailability->capacityForPeriod($user, $start, $start->endOfMonth());
    }

    public function monthlyHoursLogged(User $user, CarbonInterface $monthStart): float
    {
        $start = CarbonImmutable::instance($monthStart)->startOfMonth();
        $end = $start->endOfMonth();

        return $this->minutesToHours((int) TimeEntry::query()
            ->where('user_id', $user->id)
            ->whereBetween('spent_on', [$start->startOfDay(), $end->endOfDay()])
            ->sum('minutes'));
    }

    /**
     * Active users whose Mon–Wed total is below their scheduled-hours checkpoint.
     *
     * Run on Thursdays after the Monday-to-Wednesday checkpoint period has concluded.
     *
     * @return Collection<int, array{user: User, hours: float, target: float, threshold: float}>
     */
    public function usersBelowMidWeekThreshold(CarbonInterface $weekStart): Collection
    {
        $start = CarbonImmutable::instance($weekStart)->startOfDay();
        $endOfWednesday = $start->addDays(2);

        $users = User::query()->notificationsActive()->orderBy('name')->get();

        $totals = $this->aggregateMinutes($users->pluck('id')->all(), $start, $endOfWednesday);

        return $users->map(function (User $user) use ($totals, $start, $endOfWednesday) {
            $minutes = $totals[$user->id] ?? 0;
            $threshold = $this->scheduleAvailability->capacityForPeriod($user, $start, $endOfWednesday);

            if (! $this->isShort($minutes, $threshold)) {
                return null;
            }

            return [
                'user' => $user,
                'hours' => $this->minutesToHours($minutes),
                'target' => $user->effectiveWeeklyTarget(),
                'threshold' => $threshold,
            ];
        })
            ->filter()
            ->values();
    }

    /**
     * Active users whose total for the given week was below their weekly target.
     *
     * @return Collection<int, array{user: User, hours: float, target: float}>
     */
    public function usersWithIncompleteWeek(CarbonInterface $weekStart): Collection
    {
        $start = CarbonImmutable::instance($weekStart)->startOfDay();
        $end = $start->addDays(6);

        $users = User::query()->notificationsActive()->orderBy('name')->get();

        $totals = $this->aggregateMinutes($users->pluck('id')->all(), $start, $end);

        return $users->map(function (User $user) use ($totals) {
            $minutes = $totals[$user->id] ?? 0;
            $target = $user->effectiveWeeklyTarget();

            return $this->isShort($minutes, $target)
                ? ['user' => $user, 'hours' => $this->minutesToHours($minutes), 'target' => $target]
                : null;
        })
            ->filter()
            ->values();
    }

    /**
     * Active users whose total for the given month was below their pro-rata monthly target.
     *
     * @return Collection<int, array{user: User, hours: float, target: float}>
     */
    public function usersWithIncompleteMonth(CarbonInterface $monthStart): Collection
    {
        $start = CarbonImmutable::instance($monthStart)->startOfMonth();
        $end = $start->endOfMonth();

        $users = User::query()->notificationsActive()->orderBy('name')->get();

        $totals = $this->aggregateMinutes($users->pluck('id')->all(), $start, $end);

        return $users->map(function (User $user) use ($totals, $start) {
            $minutes = $totals[$user->id] ?? 0;
            $target = $this->monthlyTarget($user, $start);

            return $this->isShort($minutes, $target)
                ? ['user' => $user, 'hours' => $this->minutesToHours($minutes), 'target' => $target]
                : null;
        })
            ->filter()
            ->values();
    }

    /**
     * Compared in whole minutes: each entry's hours are rounded to 6 places,
     * so summed hours can land fractionally under a target that was met.
     */
    private function isShort(int $loggedMinutes, float $targetHours): bool
    {
        return (int) round($targetHours * 60) - $loggedMinutes >= self::MIN_SHORTFALL_MINUTES;
    }

    private function minutesToHours(int $minutes): float
    {
        return $minutes / 60.0;
    }

    /**
     * @param  array<int>  $userIds
     * @return array<int, int> user_id => minutes
     */
    private function aggregateMinutes(array $userIds, CarbonImmutable $start, CarbonImmutable $end): array
    {
        if ($userIds === []) {
            return [];
        }

        return TimeEntry::query()
            ->whereIn('user_id', $userIds)
            ->whereBetween('spent_on', [$start->startOfDay(), $end->endOfDay()])
            ->selectRaw('user_id, SUM(minutes) as minutes')
            ->groupBy('user_id')
            ->pluck('minutes', 'user_id')
            ->map(fn ($minutes) => (int) $minutes)
            ->all();
    }
}
