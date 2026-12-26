<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        // A company's own Cloudflare R2 bucket. A former one stays, not active, while a file is still in it.
        Schema::create('storage_buckets', function (Blueprint $table) {
            $table->id();
            // Null: the company was deleted, and its files are still being deleted.
            $table->foreignId('workspace_id')->nullable()->constrained()->nullOnDelete();
            $table->string('account_id', 32);
            $table->string('jurisdiction', 8)->nullable();
            $table->string('bucket', 63);
            // Both encrypted by the model.
            $table->text('access_key_id');
            $table->text('secret_access_key');
            $table->boolean('active')->default(true);
            // The browser reached the bucket itself, so its CORS policy is in place.
            $table->boolean('direct')->default(false);
            $table->json('last_move')->nullable();
            $table->timestamps();
            $table->index(['workspace_id', 'active']);
        });

        // Files nothing points at: originals kept after a move, and what storage would not delete.
        Schema::create('stale_files', function (Blueprint $table) {
            $table->id();
            $table->foreignId('workspace_id')->nullable()->constrained()->nullOnDelete();
            $table->string('disk', 32);
            $table->string('path');
            // Where the file is now. Null: it is gone, and this one has to go too.
            $table->string('now_disk', 32)->nullable();
            $table->string('now_path')->nullable()->index();
            $table->timestamps();
        });

        Schema::table('workspaces', function (Blueprint $table) {
            $table->string('logo_disk', 32)->default('local')->after('logo_path');
        });
        Schema::table('employee_documents', function (Blueprint $table) {
            $table->string('disk', 32)->default('local')->after('expires_on');
        });
        Schema::table('attachment_uploads', function (Blueprint $table) {
            // Links handed out before this all point at the server's own bucket.
            $table->string('disk', 32)->default('r2')->after('attachment_id');
        });
    }

    public function down(): void
    {
        Schema::table('attachment_uploads', fn (Blueprint $table) => $table->dropColumn('disk'));
        Schema::table('employee_documents', fn (Blueprint $table) => $table->dropColumn('disk'));
        Schema::table('workspaces', fn (Blueprint $table) => $table->dropColumn('logo_disk'));
        Schema::dropIfExists('stale_files');
        Schema::dropIfExists('storage_buckets');
    }
};
