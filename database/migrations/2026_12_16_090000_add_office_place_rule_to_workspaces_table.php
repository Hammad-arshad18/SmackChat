<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('workspaces', function (Blueprint $table) {
            // Offices that already use the check asked for GPS and network
            // together, so that stays their rule until the owner changes it.
            $table->string('location_mode', 16)->default('both')->after('location_restricted');
            $table->boolean('location_guards_login')->default(false)->after('location_mode');
        });
    }

    public function down(): void
    {
        Schema::table('workspaces', function (Blueprint $table) {
            $table->dropColumn(['location_mode', 'location_guards_login']);
        });
    }
};
