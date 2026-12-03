<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * shifts.is_flexible: a flexible shift ("start any time, work the shift's length", for people who work from home) is
 * never late and has no early leaving against its end; see App\Support\Attendance\DayCalculator. Existing shifts stay
 * normal shifts.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('shifts', function (Blueprint $table) {
            $table->boolean('is_flexible')->default(false)->after('weekly_offs');
        });
    }

    public function down(): void
    {
        Schema::table('shifts', function (Blueprint $table) {
            $table->dropColumn('is_flexible');
        });
    }
};
