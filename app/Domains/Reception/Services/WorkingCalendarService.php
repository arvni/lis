<?php

declare(strict_types=1);

namespace App\Domains\Reception\Services;

use App\Domains\Reception\Models\WorkingDayException;
use App\Domains\Reception\Models\WorkingWeekday;
use App\Domains\Reception\Repositories\WorkingCalendarRepository;
use Carbon\Carbon;
use Carbon\CarbonPeriod;
use Illuminate\Support\Facades\DB;

/**
 * Which days count towards turnaround time: the weekly pattern, overridden by single dates
 * (holidays, or weekend days that are worked).
 */
class WorkingCalendarService
{
    /** Used only when no weekday is marked as working, so counting days always ends. */
    private const DEFAULT_WORKING_DAYS = [
        Carbon::SUNDAY, Carbon::MONDAY, Carbon::TUESDAY, Carbon::WEDNESDAY, Carbon::THURSDAY,
    ];

    /** @var list<int>|null */
    private ?array $workingWeekdays = null;

    /** @var array<string, bool>|null date => is working */
    private ?array $exceptions = null;

    public function __construct(private readonly WorkingCalendarRepository $calendarRepository) {}

    public function isWorkingDay(Carbon $date): bool
    {
        $this->load();

        return $this->exceptions[$date->toDateString()]
            ?? in_array($date->dayOfWeek, $this->workingWeekdays ?? [], true);
    }

    public function addWorkingDays(Carbon $date, int $days): Carbon
    {
        $result = $date->copy();
        while ($days > 0) {
            $result->addDay();
            if ($this->isWorkingDay($result)) {
                $days--;
            }
        }

        return $result;
    }

    /**
     * Working days after $from's date, up to and including $to's date.
     */
    public function elapsedWorkingDays(Carbon $from, Carbon $to): int
    {
        $count = 0;
        $cursor = $from->copy()->startOfDay();
        $end = $to->copy()->startOfDay();
        while ($cursor->lt($end)) {
            $cursor->addDay();
            if ($this->isWorkingDay($cursor)) {
                $count++;
            }
        }

        return $count;
    }

    /**
     * @return array{weekdays: list<int>, exceptions: list<array{id: int, date: string, is_working: bool, title: string}>}
     */
    public function getCalendar(): array
    {
        $this->load();

        return [
            'weekdays' => $this->workingWeekdays ?? [],
            'exceptions' => array_values($this->calendarRepository->getExceptions()
                ->map(fn (WorkingDayException $exception) => [
                    'id' => $exception->id,
                    'date' => $exception->date->toDateString(),
                    'is_working' => $exception->is_working,
                    'title' => $exception->title,
                ])
                ->all()),
        ];
    }

    /**
     * @param  list<int>  $workingDays
     */
    public function updateWeekdays(array $workingDays): void
    {
        DB::transaction(function () use ($workingDays): void {
            foreach (range(0, 6) as $day) {
                $this->calendarRepository->saveWeekday($day, in_array($day, $workingDays, true));
            }
        });
        $this->forget();
    }

    /**
     * Mark every date of the range; a date already in the calendar is replaced.
     */
    public function saveExceptions(Carbon $from, Carbon $to, bool $isWorking, string $title): void
    {
        DB::transaction(function () use ($from, $to, $isWorking, $title): void {
            foreach (CarbonPeriod::create($from->copy()->startOfDay(), $to->copy()->startOfDay()) as $date) {
                $this->calendarRepository->saveException($date->toDateString(), $isWorking, $title);
            }
        });
        $this->forget();
    }

    public function deleteException(WorkingDayException $exception): void
    {
        $this->calendarRepository->deleteException($exception);
        $this->forget();
    }

    /** Read the calendar once: the day counters run for every item on the dashboard. */
    private function load(): void
    {
        if ($this->workingWeekdays !== null) {
            return;
        }

        $working = array_values($this->calendarRepository->getWeekdays()
            ->filter(fn (WorkingWeekday $weekday) => $weekday->is_working)
            ->map(fn (WorkingWeekday $weekday) => $weekday->day_of_week)
            ->all());

        $this->workingWeekdays = $working === [] ? self::DEFAULT_WORKING_DAYS : $working;
        $this->exceptions = $this->calendarRepository->getExceptions()
            ->mapWithKeys(fn (WorkingDayException $exception) => [
                $exception->date->toDateString() => $exception->is_working,
            ])
            ->all();
    }

    private function forget(): void
    {
        $this->workingWeekdays = null;
        $this->exceptions = null;
    }
}
