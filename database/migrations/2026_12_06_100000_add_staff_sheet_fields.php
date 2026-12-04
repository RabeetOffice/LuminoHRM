<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

// 1.8.0: fields from HR's staff sheet that the HRM had no place for.
//   - designations.job_description: what the role does, shown on the organization page and the employee profile.
//   - employees: personal (contact) email, father's name, marital status, the month of the next increment ("Y-m") and,
//     for sellers, a monthly sales target (whole amount, optional ISO currency, free note).
//   - employee_bank_accounts.iban.
// The login email stays employees.email (the company address); personal_email is for contacting the person only.
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('designations', function (Blueprint $table) {
            $table->text('job_description')->nullable()->after('name');
        });

        Schema::table('employees', function (Blueprint $table) {
            $table->string('personal_email')->nullable()->after('email');
            $table->string('father_name', 100)->nullable()->after('last_name');
            $table->string('marital_status', 10)->nullable()->after('gender'); // single | married | other
            $table->char('next_increment_month', 7)->nullable()->after('probation_end_date'); // "Y-m"
            $table->unsignedInteger('sales_target')->nullable()->after('next_increment_month'); // a month, whole units
            $table->char('sales_target_currency', 3)->nullable()->after('sales_target'); // GBP | EUR | AUD | USD | PKR
            $table->string('sales_target_note', 255)->nullable()->after('sales_target_currency');
        });

        Schema::table('employee_bank_accounts', function (Blueprint $table) {
            $table->string('iban', 34)->nullable()->after('account_number');
        });
    }

    public function down(): void
    {
        Schema::table('employee_bank_accounts', function (Blueprint $table) {
            $table->dropColumn('iban');
        });

        Schema::table('employees', function (Blueprint $table) {
            $table->dropColumn(['personal_email', 'father_name', 'marital_status', 'next_increment_month', 'sales_target', 'sales_target_currency', 'sales_target_note']);
        });

        Schema::table('designations', function (Blueprint $table) {
            $table->dropColumn('job_description');
        });
    }
};
