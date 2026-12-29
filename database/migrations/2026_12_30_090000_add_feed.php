<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * The company feed: posts of pictures and documents, with comments and reactions.
     * No file row is ever deleted by a cascade from a post: its object has to go first.
     */
    public function up(): void
    {
        Schema::create('feed_settings', function (Blueprint $table) {
            $table->id();
            $table->foreignId('workspace_id')->unique()->constrained()->cascadeOnDelete();
            $table->boolean('enabled')->default(false);
            // `everyone`, or `chosen`: people with feed.post.
            $table->string('posting', 10)->default('everyone');
            $table->boolean('comments')->default(true);
            $table->boolean('reactions')->default(true);
            $table->unsignedTinyInteger('max_files')->default(10);
            $table->timestamps();
        });

        Schema::create('feed_posts', function (Blueprint $table) {
            $table->id();
            $table->foreignId('workspace_id')->constrained()->cascadeOnDelete();
            // The name stays beside the account: someone who left still said it.
            $table->foreignId('user_id')->nullable()->constrained()->nullOnDelete();
            $table->string('author_name', 120);
            // Encrypted. The server can read it: the feed is not end to end.
            $table->text('body')->nullable();
            $table->json('mentions')->nullable();
            // A post that is sent twice is made once.
            $table->string('client_id', 64)->nullable();
            $table->unsignedInteger('comments_count')->default(0);
            $table->timestamp('pinned_at')->nullable();
            $table->timestamp('edited_at')->nullable();
            // Stays for a while as a mark that it is gone, so open pages can drop it.
            $table->timestamp('deleted_at')->nullable();
            $table->timestamps();
            $table->unique(['user_id', 'client_id']);
            $table->index(['workspace_id', 'deleted_at', 'id']);
            $table->index(['workspace_id', 'updated_at']);
        });

        Schema::create('feed_files', function (Blueprint $table) {
            $table->id();
            $table->foreignId('workspace_id')->constrained()->cascadeOnDelete();
            // Null until it is posted, and again when its post is gone: then it is swept.
            $table->foreignId('feed_post_id')->nullable()->constrained()->nullOnDelete();
            $table->foreignId('user_id')->nullable()->constrained()->nullOnDelete();
            $table->unsignedTinyInteger('position')->default(0);
            $table->string('disk', 40);
            $table->string('path');
            // A small copy of a picture. It has a disk of its own: files are moved to a new bucket one at a time.
            $table->string('thumb_disk', 40)->nullable();
            $table->string('thumb_path')->nullable();
            $table->string('original_name', 180);
            $table->string('extension', 10);
            $table->unsignedBigInteger('size');
            $table->unsignedInteger('width')->nullable();
            $table->unsignedInteger('height')->nullable();
            $table->timestamps();
            $table->index(['feed_post_id', 'position']);
            $table->index(['workspace_id', 'disk']);
            $table->index(['feed_post_id', 'created_at']);
        });

        Schema::create('feed_uploads', function (Blueprint $table) {
            $table->id();
            $table->foreignId('workspace_id')->constrained()->cascadeOnDelete();
            $table->foreignId('user_id')->constrained()->cascadeOnDelete();
            $table->foreignId('feed_file_id')->nullable()->constrained()->nullOnDelete();
            $table->string('disk', 40);
            $table->string('path');
            $table->string('original_name', 180);
            $table->string('extension', 10);
            $table->unsignedBigInteger('size');
            $table->timestamp('expires_at')->nullable()->index();
            $table->timestamps();
            $table->index('disk');
        });

        Schema::create('feed_comments', function (Blueprint $table) {
            $table->id();
            $table->foreignId('feed_post_id')->constrained()->cascadeOnDelete();
            $table->foreignId('user_id')->nullable()->constrained()->nullOnDelete();
            $table->string('author_name', 120);
            $table->text('body');
            $table->json('mentions')->nullable();
            $table->string('client_id', 64)->nullable();
            $table->timestamps();
            $table->unique(['user_id', 'client_id']);
            $table->index(['feed_post_id', 'id']);
        });

        Schema::create('feed_reactions', function (Blueprint $table) {
            $table->id();
            $table->foreignId('feed_post_id')->constrained()->cascadeOnDelete();
            $table->foreignId('user_id')->constrained()->cascadeOnDelete();
            $emoji = $table->string('emoji', 16);
            // The usual collation of MySQL holds all emoji for the same letter, and the unique key
            // below would then take one emoji a person and post. SQLite compares bytes as it is.
            if (in_array(DB::connection()->getDriverName(), ['mysql', 'mariadb'], true)) {
                $emoji->collation('utf8mb4_bin');
            }
            $table->timestamp('created_at')->nullable();
            $table->unique(['feed_post_id', 'user_id', 'emoji']);
        });

        Schema::table('workspace_members', function (Blueprint $table) {
            // The newest post this person has had on the screen. It only goes up.
            $table->unsignedBigInteger('feed_seen_post_id')->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('workspace_members', function (Blueprint $table) {
            $table->dropColumn('feed_seen_post_id');
        });

        foreach (['feed_reactions', 'feed_comments', 'feed_uploads', 'feed_files', 'feed_posts', 'feed_settings'] as $table) {
            Schema::dropIfExists($table);
        }
    }
};
