<?php

use App\Support\AccessSync;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;
use Spatie\Permission\Models\Permission;
use Spatie\Permission\PermissionRegistrar;

// Data migration (live runs it from System > Updates): adds increments.manage and increments.approve to Admin and HR
// (config/hrm.php), and deletes the KPI / review permissions, whose screens are gone. Deleting a permission row also
// removes it from every role and user (cascading foreign keys). The KPI and review tables and rows are kept. Idempotent.
return new class extends Migration
{
    private const REMOVED = ['performance.manage', 'performance.review-team'];

    public function up(): void
    {
        (new AccessSync)->syncRolesAndPermissions();

        DB::transaction(function (): void {
            Permission::query()->whereIn('name', self::REMOVED)->where('guard_name', 'web')->get()
                ->each(fn (Permission $permission) => $permission->delete());
        });

        app(PermissionRegistrar::class)->forgetCachedPermissions();
    }

    public function down(): void
    {
        // Intentionally empty: permissions are never restored on rollback.
    }
};
