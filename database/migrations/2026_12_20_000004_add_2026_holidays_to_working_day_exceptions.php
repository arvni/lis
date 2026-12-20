<?php

declare(strict_types=1);

use Carbon\CarbonPeriod;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * The 2026 holidays as entered in the HR app, so TAT doesn't count them as working days.
 * Later ones are added on the TAT dashboard.
 */
return new class extends Migration
{
    /** @var list<array{string, string, string}> from, to, title */
    private const HOLIDAYS = [
        ['2026-01-15', '2026-01-15', "Sultan's Accession Day Holiday"],
        ['2026-01-18', '2026-01-18', "Al Isra' Wal Miraj Holiday"],
        ['2026-03-19', '2026-03-23', 'Eid al-Fitr Holidays'],
        ['2026-05-26', '2026-05-30', 'Eid al-Adha Holidays'],
        ['2026-06-18', '2026-06-18', 'Hijri New Year (Islamic New Year) Holiday'],
        ['2026-08-27', '2026-08-27', "Prophet's Birthday (Mawlid Al-Nabawi) Holiday"],
        ['2026-11-25', '2026-11-26', 'National Day Holiday'],
        ['2026-11-28', '2026-11-28', 'National Day'],
    ];

    public function up(): void
    {
        DB::table('working_day_exceptions')->insertOrIgnore($this->rows());
    }

    public function down(): void
    {
        foreach ($this->rows() as $row) {
            DB::table('working_day_exceptions')
                ->where('date', $row['date'])
                ->where('title', $row['title'])
                ->delete();
        }
    }

    /**
     * @return list<array<string, mixed>>
     */
    private function rows(): array
    {
        $rows = [];
        foreach (self::HOLIDAYS as [$from, $to, $title]) {
            foreach (CarbonPeriod::create($from, $to) as $date) {
                $rows[] = [
                    'date' => $date->toDateString(),
                    'is_working' => false,
                    'title' => $title,
                    'created_at' => now(),
                    'updated_at' => now(),
                ];
            }
        }

        return $rows;
    }
};
