<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * A second reporting manager ("Also reports to"): employees.second_manager_id, optional. Either manager may decide the
 * manager step of leave, attendance corrections and exits, and both see the person as part of their team
 * (App\Models\Employee::scopeReportingTo). The performance review stays with the first manager (manager_id) only, and
 * the organization chart keeps placing people under the first manager. Deleting the manager's row clears the field,
 * as for manager_id.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('employees', function (Blueprint $table) {
            $table->foreignId('second_manager_id')->nullable()->after('manager_id')->constrained('employees')->nullOnDelete();
            $table->index('second_manager_id');
        });
    }

    public function down(): void
    {
        Schema::table('employees', function (Blueprint $table) {
            $table->dropForeign(['second_manager_id']);
            $table->dropIndex(['second_manager_id']);
            $table->dropColumn('second_manager_id');
        });
    }
};
