<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        // TAT does not run while an acceptance waits for pooling; it starts here.
        Schema::table('acceptances', function (Blueprint $table) {
            $table->timestamp('pooling_ended_at')->nullable()->after('waiting_for_pooling');
        });
    }

    public function down(): void
    {
        Schema::table('acceptances', function (Blueprint $table) {
            $table->dropColumn('pooling_ended_at');
        });
    }
};
