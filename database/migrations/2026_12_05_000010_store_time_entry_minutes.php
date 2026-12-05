<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Time entries were stored as hours to 2 decimal places, which cannot hold
 * most minute values exactly (0:05 → 0.08h = 4.8 min), so day and report
 * totals drifted by a minute or more. Whole minutes are now the source of
 * truth and hours are derived from them at 6 decimal places.
 *
 * Every stored value is within 0.3 minutes of the minutes originally
 * entered, so ROUND(hours * 60) recovers them exactly.
 *
 * Only entries from December 2026 onwards have their hours recalculated.
 * Earlier entries keep their stored hours so reports already issued for
 * those months do not change.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('time_entries', function (Blueprint $table) {
            $table->unsignedInteger('minutes')->default(0)->after('hours');
        });

        DB::table('time_entries')->update(['minutes' => DB::raw('ROUND(hours * 60)')]);

        Schema::table('time_entries', function (Blueprint $table) {
            $table->decimal('hours', 8, 6)->change();
        });

        // The 60.000000 literal keeps MySQL from truncating the quotient to 4 places.
        DB::table('time_entries')
            ->where('spent_on', '>=', '2026-12-01')
            ->update(['hours' => DB::raw('ROUND(minutes / 60.000000, 6)')]);

        Schema::table('month_lock_snapshots', function (Blueprint $table) {
            $table->decimal('hours', 14, 6)->change();
        });
    }

    public function down(): void
    {
        DB::table('time_entries')->update(['hours' => DB::raw('ROUND(hours, 2)')]);

        Schema::table('time_entries', function (Blueprint $table) {
            $table->decimal('hours', 5, 2)->change();
            $table->dropColumn('minutes');
        });

        Schema::table('month_lock_snapshots', function (Blueprint $table) {
            $table->decimal('hours', 10, 2)->change();
        });
    }
};
