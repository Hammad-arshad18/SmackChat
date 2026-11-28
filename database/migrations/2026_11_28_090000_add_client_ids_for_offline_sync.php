<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * The phone's offline outbox sends each item with an id it made itself. When a
 * reply is lost and the item is sent again, the server finds the first copy by
 * that id instead of saving a second one.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('messages', function (Blueprint $table) {
            $table->string('client_id', 64)->nullable()->after('user_id');
            // NULLs never collide (MySQL and SQLite), so rows without an id are unaffected.
            // client_id leads so MySQL never mistakes this for the user_id foreign key's index.
            $table->unique(['client_id', 'user_id']);
        });

        Schema::table('attendance_events', function (Blueprint $table) {
            $table->string('client_id', 64)->nullable()->after('happened_at');
            $table->unique(['client_id', 'attendance_day_id']);
        });
    }

    public function down(): void
    {
        Schema::table('attendance_events', function (Blueprint $table) {
            $table->dropUnique(['client_id', 'attendance_day_id']);
            $table->dropColumn('client_id');
        });

        Schema::table('messages', function (Blueprint $table) {
            $table->dropUnique(['client_id', 'user_id']);
            $table->dropColumn('client_id');
        });
    }
};
