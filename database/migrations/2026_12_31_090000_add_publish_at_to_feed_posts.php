<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /** A post can wait for its time. While it has one, only its author sees it. */
    public function up(): void
    {
        Schema::table('feed_posts', function (Blueprint $table) {
            $table->timestamp('publish_at')->nullable()->index();
        });
    }

    public function down(): void
    {
        Schema::table('feed_posts', function (Blueprint $table) {
            $table->dropIndex(['publish_at']);
            $table->dropColumn('publish_at');
        });
    }
};
