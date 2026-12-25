<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Punches from office attendance machines, sent by the SmackChat Connector.
 * docs/biotime-attendance-plan.md explains how the parts fit.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('offices', function (Blueprint $table) {
            $table->id();
            $table->foreignId('workspace_id')->constrained()->cascadeOnDelete();
            $table->string('name', 80);
            // app: SmackChat's buttons. machine: the attendance machine. both: either.
            $table->string('attendance_type', 16)->default('app');
            // The first day the machine's punches make the day. Null while the type is app.
            $table->date('machine_since')->nullable();
            $table->timestamps();
            $table->unique(['workspace_id', 'name']);
        });

        // One BioTime installation. Its punch ids and employee codes repeat in another one.
        Schema::create('biotime_servers', function (Blueprint $table) {
            $table->id();
            $table->foreignId('workspace_id')->constrained()->cascadeOnDelete();
            $table->string('key', 40)->unique();
            $table->string('timezone')->default('UTC');
            $table->timestamps();
        });

        // One office token. The token itself is not stored.
        Schema::create('attendance_connectors', function (Blueprint $table) {
            $table->id();
            $table->foreignId('workspace_id')->constrained()->cascadeOnDelete();
            $table->foreignId('office_id')->constrained()->cascadeOnDelete();
            $table->foreignId('biotime_server_id')->nullable()->constrained()->nullOnDelete();
            $table->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
            $table->string('jti', 64)->unique();
            $table->string('hint', 8);
            $table->string('installation_id', 64)->nullable();
            $table->string('computer_name', 120)->nullable();
            $table->string('version', 20)->nullable();
            $table->timestamp('last_seen_at')->nullable();
            $table->boolean('biotime_ok')->default(false);
            $table->boolean('paused')->default(false);
            $table->string('last_error', 500)->nullable();
            $table->timestamp('warned_at')->nullable();
            $table->timestamp('revoked_at')->nullable();
            $table->timestamps();
        });

        Schema::create('attendance_terminals', function (Blueprint $table) {
            $table->id();
            $table->foreignId('workspace_id')->constrained()->cascadeOnDelete();
            $table->foreignId('office_id')->nullable()->constrained()->nullOnDelete();
            $table->string('serial', 64);
            $table->string('name', 120);
            $table->string('area', 120)->nullable();
            $table->timestamps();
            $table->unique(['workspace_id', 'serial']);
        });

        // A BioTime employee, and who that is in SmackChat once someone says so.
        Schema::create('attendance_identities', function (Blueprint $table) {
            $table->id();
            $table->foreignId('workspace_id')->constrained()->cascadeOnDelete();
            $table->foreignId('biotime_server_id')->constrained()->cascadeOnDelete();
            $table->foreignId('user_id')->nullable()->constrained()->nullOnDelete();
            $table->string('code', 64);
            $table->string('name', 160);
            $table->string('department', 120)->nullable();
            $table->timestamps();
            $table->unique(['biotime_server_id', 'code']);
        });

        // Every original punch. Never edited: days are worked out from these.
        Schema::create('attendance_punches', function (Blueprint $table) {
            $table->id();
            $table->foreignId('workspace_id')->constrained()->cascadeOnDelete();
            $table->foreignId('biotime_server_id')->constrained()->cascadeOnDelete();
            $table->foreignId('office_id')->constrained()->cascadeOnDelete();
            $table->foreignId('attendance_terminal_id')->nullable()->constrained()->nullOnDelete();
            $table->foreignId('attendance_identity_id')->constrained()->cascadeOnDelete();
            $table->string('external_id', 64);
            // dateTime, not timestamp: old punches must not meet MySQL's timestamp limits.
            $table->dateTime('punched_at');
            $table->date('work_date');
            $table->string('state', 16)->nullable();
            $table->timestamps();
            $table->unique(['biotime_server_id', 'external_id']);
            $table->index(['attendance_identity_id', 'work_date']);
            $table->index(['office_id', 'work_date']);
        });

        Schema::create('attendance_imports', function (Blueprint $table) {
            $table->id();
            $table->foreignId('attendance_connector_id')->constrained()->cascadeOnDelete();
            $table->foreignId('office_id')->constrained()->cascadeOnDelete();
            $table->string('external_id', 64);
            $table->date('until');
            $table->boolean('done')->default(false);
            $table->json('months');
            $table->timestamps();
            $table->unique(['attendance_connector_id', 'external_id'], 'attendance_imports_connector_external_unique');
        });

        // Days waiting to be worked out again. The scheduler empties this a little at a time.
        Schema::create('attendance_rebuilds', function (Blueprint $table) {
            $table->id();
            $table->foreignId('workspace_id')->constrained()->cascadeOnDelete();
            $table->foreignId('user_id')->constrained()->cascadeOnDelete();
            $table->date('work_date');
            $table->unique(['workspace_id', 'user_id', 'work_date']);
        });

        Schema::table('workspace_members', function (Blueprint $table) {
            // Null means the workspace's first office.
            $table->foreignId('office_id')->nullable()->constrained()->nullOnDelete();
        });

        Schema::table('attendance_days', function (Blueprint $table) {
            $table->string('source', 16)->default('app');
            $table->foreignId('office_id')->nullable()->constrained()->nullOnDelete();
            // A machine day is settled after the cutoff. Until then a return from lunch reopens it.
            $table->timestamp('filed_at')->nullable();
            $table->boolean('missing_checkout')->default(false);
            $table->boolean('needs_review')->default(false);
            $table->timestamp('corrected_at')->nullable();
            $table->foreignId('corrected_by')->nullable()->constrained('users')->nullOnDelete();
        });

        Schema::table('attendance_events', function (Blueprint $table) {
            $table->string('source', 16)->default('app');
            // Kept for the record, but the day is now worked out from other events.
            $table->boolean('superseded')->default(false);
        });

        DB::table('workspaces')->orderBy('id')->chunkById(200, function ($workspaces) {
            DB::table('offices')->insert($workspaces->map(fn ($workspace) => [
                'workspace_id' => $workspace->id,
                'name' => 'Main office',
                'attendance_type' => 'app',
                'created_at' => now(),
                'updated_at' => now(),
            ])->all());
        });
    }

    public function down(): void
    {
        Schema::table('attendance_events', function (Blueprint $table) {
            $table->dropColumn(['source', 'superseded']);
        });
        Schema::table('attendance_days', function (Blueprint $table) {
            $table->dropConstrainedForeignId('corrected_by');
            $table->dropConstrainedForeignId('office_id');
            $table->dropColumn(['source', 'filed_at', 'missing_checkout', 'needs_review', 'corrected_at']);
        });
        Schema::table('workspace_members', function (Blueprint $table) {
            $table->dropConstrainedForeignId('office_id');
        });
        foreach (['attendance_rebuilds', 'attendance_imports', 'attendance_punches', 'attendance_identities', 'attendance_terminals', 'attendance_connectors', 'biotime_servers', 'offices'] as $table) {
            Schema::dropIfExists($table);
        }
    }
};
