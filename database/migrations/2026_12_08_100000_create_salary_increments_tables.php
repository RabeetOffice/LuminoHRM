<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Growth > Increments. One row per decision about a person's increment cycle: a proposal (pending, then approved or
 * rejected) or a skipped cycle. An approved row points at the salary profile it created. Money in integer paisa,
 * percentages in basis points; months are "Y-m" strings. The KPI and review tables are left as they are (history).
 *
 * increment_reminders: which (person, due month) the daily reminder has already mailed, so each is mailed once.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('salary_increments', function (Blueprint $table) {
            $table->id();
            $table->foreignId('employee_id')->constrained('employees')->restrictOnDelete();
            $table->string('status', 10); // config('hrm.increments.statuses')
            $table->char('cycle_month', 7); // the due month this decision is about
            $table->char('effective_month', 7)->nullable(); // proposals only: the new salary starts on the 1st
            $table->unsignedTinyInteger('rating')->nullable(); // 1 to 5 on the scale in Settings
            $table->string('rating_label', 40)->nullable(); // the scale's label when it was proposed
            $table->unsignedBigInteger('old_basic')->nullable(); // paisa a month
            $table->unsignedBigInteger('new_basic')->nullable(); // paisa a month
            $table->string('strengths', 2000)->nullable();
            $table->string('improvements', 2000)->nullable();
            $table->json('attendance')->nullable(); // {from, to, late, absent, half_day, on_leave} at proposal time
            $table->unsignedInteger('sales_target')->nullable(); // a month, whole units of sales_currency
            $table->char('sales_currency', 3)->nullable();
            $table->unsignedInteger('sales_achieved')->nullable(); // typed by HR: the app records no sales
            $table->string('reason', 500)->nullable(); // why it was skipped or rejected
            $table->foreignId('salary_profile_id')->nullable()->constrained('salary_profiles')->nullOnDelete();
            $table->foreignId('proposed_by')->nullable()->constrained('users')->nullOnDelete();
            $table->foreignId('decided_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamp('decided_at')->nullable();
            $table->timestamps();

            $table->index(['employee_id', 'status']);
        });

        Schema::create('increment_reminders', function (Blueprint $table) {
            $table->id();
            $table->foreignId('employee_id')->constrained('employees')->cascadeOnDelete();
            $table->char('due_month', 7);
            $table->timestamp('sent_at');

            $table->unique(['employee_id', 'due_month']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('increment_reminders');
        Schema::dropIfExists('salary_increments');
    }
};
