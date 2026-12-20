<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        // 0 = Sunday … 6 = Saturday, as Carbon's dayOfWeek.
        Schema::create('working_weekdays', function (Blueprint $table) {
            $table->id();
            $table->unsignedTinyInteger('day_of_week')->unique();
            $table->boolean('is_working');
            $table->timestamps();
        });

        // The week TAT was counted with until now: Friday and Saturday off.
        DB::table('working_weekdays')->insert(array_map(fn (int $day) => [
            'day_of_week' => $day,
            'is_working' => ! in_array($day, [5, 6], true),
            'created_at' => now(),
            'updated_at' => now(),
        ], range(0, 6)));

        // A single date that differs from its weekday: a holiday, or a weekend day that is worked.
        Schema::create('working_day_exceptions', function (Blueprint $table) {
            $table->id();
            $table->date('date')->unique();
            $table->boolean('is_working')->default(false);
            $table->string('title');
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('working_day_exceptions');
        Schema::dropIfExists('working_weekdays');
    }
};
