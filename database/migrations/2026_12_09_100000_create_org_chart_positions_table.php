<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * The organization chart's saved layout: one shared company layout, one row per placed card (canvas pixels, the card's
 * top-left corner). A person without a row is placed by the automatic layout near their manager. The row goes with
 * the employee (cascade); "Auto arrange" deletes every row.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('org_chart_positions', function (Blueprint $table) {
            $table->id();
            $table->foreignId('employee_id')->unique()->constrained('employees')->cascadeOnDelete();
            $table->integer('x');
            $table->integer('y');
            $table->foreignId('updated_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('org_chart_positions');
    }
};
