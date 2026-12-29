<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('workspace_members', function (Blueprint $table) {
            // Still a member, with everything of theirs in place, but the workspace does not open for them.
            $table->timestamp('access_revoked_at')->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('workspace_members', fn (Blueprint $table) => $table->dropColumn('access_revoked_at'));
    }
};
