<?php

declare(strict_types=1);

namespace App\Domains\Reception\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Carbon;

/**
 * A date that differs from its weekday: a holiday, or a weekend day that is worked.
 *
 * @property int $id
 * @property Carbon $date
 * @property bool $is_working
 * @property string $title
 */
class WorkingDayException extends Model
{
    protected $fillable = [
        'date',
        'is_working',
        'title',
    ];

    protected $casts = [
        'date' => 'date:Y-m-d',
        'is_working' => 'boolean',
    ];
}
