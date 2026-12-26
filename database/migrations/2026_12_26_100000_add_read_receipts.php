<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * The newest message each person has had on their screen. `last_read_at` cannot say that: marking
 * everything read and changing who is in a channel move it too. Nothing is filled in from it.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('channel_user', function (Blueprint $table) {
            // No foreign key: the message it names is pruned one day, and the place still counts.
            $table->unsignedBigInteger('last_seen_message_id')->nullable();
        });
        Schema::table('users', function (Blueprint $table) {
            $table->boolean('read_receipts')->default(true);
        });
    }

    public function down(): void
    {
        Schema::table('channel_user', fn (Blueprint $table) => $table->dropColumn('last_seen_message_id'));
        Schema::table('users', fn (Blueprint $table) => $table->dropColumn('read_receipts'));
    }
};
