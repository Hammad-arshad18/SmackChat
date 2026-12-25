<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    /**
     * A touch after working hours became a check-out, but a day is only worked out again when
     * a punch arrives. The days still running are queued here, so they follow the new rule now
     * and not at their next punch or the cutoff. `smackchat:build-attendance` does the work.
     */
    public function up(): void
    {
        DB::table('attendance_rebuilds')->insertOrIgnoreUsing(
            ['workspace_id', 'user_id', 'work_date'],
            DB::table('attendance_days')
                ->where('source', '!=', 'app')
                ->whereNull('filed_at')
                ->whereNull('corrected_at')
                // The date alone: SQLite keeps a time beside it, and the queue is looked up by date.
                ->select('workspace_id', 'user_id', DB::raw('date(work_date)')),
        );
    }

    public function down(): void
    {
        // Nothing to undo: a queued day is only worked out again from its own punches.
    }
};
