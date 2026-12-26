<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/** Changes SmackChat asks for in BioTime. The connector collects them; this server never calls an office. */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('biotime_commands', function (Blueprint $table) {
            $table->id();
            $table->foreignId('workspace_id')->constrained()->cascadeOnDelete();
            $table->foreignId('biotime_server_id')->constrained()->cascadeOnDelete();
            // Null for someone who is not in BioTime yet.
            $table->foreignId('attendance_identity_id')->nullable()->constrained()->cascadeOnDelete();
            $table->foreignId('user_id')->nullable()->constrained()->nullOnDelete();
            $table->foreignId('requested_by')->nullable()->constrained('users')->nullOnDelete();
            $table->foreignId('attendance_connector_id')->nullable()->constrained()->nullOnDelete();
            $table->string('type', 16);
            $table->string('code', 64);
            // Kept here: the person may be gone from the workspace when this is read.
            $table->string('name', 160);
            $table->json('payload');
            $table->string('status', 16)->default('waiting');
            $table->string('error', 40)->nullable();
            $table->unsignedInteger('attempts')->default(0);
            $table->timestamp('lease_until')->nullable();
            $table->timestamp('warned_at')->nullable();
            $table->timestamp('finished_at')->nullable();
            $table->timestamps();
            $table->index(['biotime_server_id', 'status']);
            $table->index(['workspace_id', 'created_at']);
        });

        Schema::table('attendance_identities', function (Blueprint $table) {
            // Who this was before they left, so that coming back finds them again.
            $table->foreignId('former_user_id')->nullable()->constrained('users')->nullOnDelete();
            $table->json('areas')->nullable();
            $table->json('blocked_areas')->nullable();
            $table->timestamp('blocked_at')->nullable();
            $table->timestamp('use_warned_at')->nullable();
        });

        Schema::table('attendance_connectors', function (Blueprint $table) {
            $table->boolean('changes_allowed')->default(false);
        });

        Schema::table('attendance_terminals', function (Blueprint $table) {
            $table->unsignedBigInteger('area_id')->nullable();
            $table->timestamp('last_activity_at')->nullable();
        });

        Schema::table('biotime_servers', function (Blueprint $table) {
            $table->json('departments')->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('biotime_servers', fn (Blueprint $table) => $table->dropColumn('departments'));
        Schema::table('attendance_terminals', fn (Blueprint $table) => $table->dropColumn(['area_id', 'last_activity_at']));
        Schema::table('attendance_connectors', fn (Blueprint $table) => $table->dropColumn('changes_allowed'));
        Schema::table('attendance_identities', function (Blueprint $table) {
            $table->dropConstrainedForeignId('former_user_id');
            $table->dropColumn(['areas', 'blocked_areas', 'blocked_at', 'use_warned_at']);
        });
        Schema::dropIfExists('biotime_commands');
    }
};
