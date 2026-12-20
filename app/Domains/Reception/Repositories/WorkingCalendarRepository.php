<?php

declare(strict_types=1);

namespace App\Domains\Reception\Repositories;

use App\Domains\Reception\Models\WorkingDayException;
use App\Domains\Reception\Models\WorkingWeekday;
use App\Domains\Shared\Traits\LogsUserActivity;
use Illuminate\Database\Eloquent\Collection;

class WorkingCalendarRepository
{
    use LogsUserActivity;

    /**
     * @return Collection<int, WorkingWeekday>
     */
    public function getWeekdays(): Collection
    {
        return WorkingWeekday::query()->orderBy('day_of_week')->get();
    }

    /**
     * @return Collection<int, WorkingDayException>
     */
    public function getExceptions(): Collection
    {
        return WorkingDayException::query()->orderByDesc('date')->get();
    }

    public function saveWeekday(int $dayOfWeek, bool $isWorking): void
    {
        $weekday = WorkingWeekday::query()->firstOrNew(['day_of_week' => $dayOfWeek]);
        $weekday->is_working = $isWorking;
        if ($weekday->isDirty()) {
            $weekday->save();
            $this->logUpdated($weekday);
        }
    }

    public function saveException(string $date, bool $isWorking, string $title): void
    {
        $exception = WorkingDayException::query()->whereDate('date', $date)->first()
            ?? new WorkingDayException(['date' => $date]);
        $exception->fill(['is_working' => $isWorking, 'title' => $title]);
        if ($exception->isDirty()) {
            $exception->save();
            $exception->wasRecentlyCreated ? $this->logCreated($exception) : $this->logUpdated($exception);
        }
    }

    public function deleteException(WorkingDayException $exception): void
    {
        $exception->delete();
        $this->logDeleted($exception);
    }
}
