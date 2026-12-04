<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

// An employee may be added before the company (login) email is known: employees.email becomes nullable. The unique
// index stays; MySQL, MariaDB and SQLite all allow many NULLs in a unique column.
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('employees', function (Blueprint $table) {
            $table->string('email')->nullable()->change();
        });
    }

    public function down(): void
    {
        // Not reversible once someone has no email: a NOT NULL column cannot hold them.
        if (DB::table('employees')->whereNull('email')->exists()) {
            return;
        }

        Schema::table('employees', function (Blueprint $table) {
            $table->string('email')->nullable(false)->change();
        });
    }
};
