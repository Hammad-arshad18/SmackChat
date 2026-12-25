<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('attendance_connectors', function (Blueprint $table) {
            $table->timestamp('synced_at')->nullable()->after('last_seen_at');
        });

        DB::table('attendance_connectors')
            ->where('biotime_ok', true)->where('paused', false)->whereNull('last_error')
            ->update(['synced_at' => DB::raw('last_seen_at')]);
    }

    public function down(): void
    {
        Schema::table('attendance_connectors', function (Blueprint $table) {
            $table->dropColumn('synced_at');
        });
    }
};
