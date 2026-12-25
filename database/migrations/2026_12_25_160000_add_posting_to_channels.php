<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        // Who can send in a private channel: everyone in it, or the people marked in channel_user.
        Schema::table('channels', function (Blueprint $table) {
            $table->string('posting', 16)->default('everyone')->after('type');
        });

        Schema::table('channel_user', function (Blueprint $table) {
            $table->boolean('can_post')->default(false)->after('user_id');
        });
    }

    public function down(): void
    {
        Schema::table('channel_user', function (Blueprint $table) {
            $table->dropColumn('can_post');
        });

        Schema::table('channels', function (Blueprint $table) {
            $table->dropColumn('posting');
        });
    }
};
