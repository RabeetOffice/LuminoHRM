<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Clock in / clock out from the portal, for people who cannot use the attendance machine (work from home, another
 * office):
 *   - employees.portal_punch: HR / Admin allow it per person (default off).
 *   - device_punches.device_id becomes nullable: a portal punch (source "portal") comes from no machine. Chosen over a
 *     virtual "Web portal" devices row because every devices row is a machine to the rest of the app: /iclock accepts
 *     uploads from any active serial (a machine posting SN=PORTAL could then store punches for anyone), and Settings >
 *     ZKTeco Device would list it as an offline machine and offer it commands. With no row there is nothing to hide or
 *     impersonate; readers of device_punches already treat the device as optional (Raw Punches shows "Web portal").
 *     The unique (device_id, device_user_id, punch_time) key does not cover NULLs, so portal punches are de-duplicated
 *     by the 60-second guard in PortalPunchController instead.
 *   - device_punches.ip_address: the address a portal punch was made from (IPv6 fits in 45). Null for machine punches.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('employees', function (Blueprint $table) {
            $table->boolean('portal_punch')->default(false)->after('attendance_exempt');
        });

        Schema::table('device_punches', function (Blueprint $table) {
            $table->unsignedBigInteger('device_id')->nullable()->change();
            $table->string('ip_address', 45)->nullable()->after('source');
        });
    }

    public function down(): void
    {
        // Portal punches have no device: they cannot stay once device_id is required again.
        DB::table('device_punches')->whereNull('device_id')->delete();

        Schema::table('device_punches', function (Blueprint $table) {
            $table->dropColumn('ip_address');
            $table->unsignedBigInteger('device_id')->nullable(false)->change();
        });

        Schema::table('employees', function (Blueprint $table) {
            $table->dropColumn('portal_punch');
        });
    }
};
