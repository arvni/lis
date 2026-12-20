<?php

declare(strict_types=1);

namespace App\Domains\Reception\Models;

use Illuminate\Database\Eloquent\Model;

/**
 * Whether a day of the week is normally worked (0 = Sunday … 6 = Saturday).
 *
 * @property int $id
 * @property int $day_of_week
 * @property bool $is_working
 */
class WorkingWeekday extends Model
{
    protected $fillable = [
        'day_of_week',
        'is_working',
    ];

    protected $casts = [
        'day_of_week' => 'integer',
        'is_working' => 'boolean',
    ];
}
