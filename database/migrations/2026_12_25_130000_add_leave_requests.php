<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Leave: the types a workspace allows, how many days a year, who asked, and the days they got.
 * Amounts are whole numbers of half days: 1 is half a day, 2 is a day.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('leave_types', function (Blueprint $table) {
            $table->id();
            $table->foreignId('workspace_id')->constrained()->cascadeOnDelete();
            $table->string('name', 60);
            $table->string('counting', 16)->default('working');
            $table->boolean('active')->default(true);
            // The first year whose unused days may move on. Earlier leave was never recorded here.
            $table->unsignedSmallInteger('first_year');
            $table->timestamps();
            $table->unique(['workspace_id', 'name']);
        });

        // What applies from a year on. A change this year leaves the years before it alone.
        Schema::create('leave_quotas', function (Blueprint $table) {
            $table->id();
            $table->foreignId('leave_type_id')->constrained()->cascadeOnDelete();
            $table->foreignId('user_id')->nullable()->constrained()->cascadeOnDelete();
            // The user id, or 0 for everyone: a null would not count as a duplicate in the unique key.
            $table->unsignedBigInteger('scope_key')->default(0);
            $table->unsignedSmallInteger('from_year');
            $table->string('mode', 16);
            $table->unsignedSmallInteger('units')->nullable();
            $table->unsignedSmallInteger('carry_units')->default(0);
            $table->timestamps();
            $table->unique(['leave_type_id', 'scope_key', 'from_year']);
        });

        Schema::create('leave_requests', function (Blueprint $table) {
            $table->id();
            $table->foreignId('workspace_id')->constrained()->cascadeOnDelete();
            $table->foreignId('user_id')->constrained()->cascadeOnDelete();
            $table->foreignId('leave_type_id')->constrained()->cascadeOnDelete();
            $table->date('start_date');
            $table->date('end_date');
            $table->string('half', 16)->nullable();
            // How the days were counted when it was approved; the type may change later.
            $table->string('counting', 16)->nullable();
            $table->string('status', 16)->default('pending');
            $table->text('reason')->nullable(); // Encrypted.
            $table->text('note')->nullable(); // Encrypted.
            $table->foreignId('decided_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamp('decided_at')->nullable();
            $table->foreignId('cancelled_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamp('cancelled_at')->nullable();
            $table->timestamps();
            $table->index(['workspace_id', 'status']);
            $table->index(['workspace_id', 'user_id', 'start_date']);
        });

        // One row per day of approved leave, with how much of it is paid out of the quota.
        Schema::create('leave_days', function (Blueprint $table) {
            $table->id();
            $table->foreignId('leave_request_id')->constrained()->cascadeOnDelete();
            $table->foreignId('workspace_id')->constrained()->cascadeOnDelete();
            $table->foreignId('user_id')->constrained()->cascadeOnDelete();
            $table->foreignId('leave_type_id')->constrained()->cascadeOnDelete();
            $table->date('date');
            $table->unsignedTinyInteger('units');
            $table->unsignedTinyInteger('paid_units');
            $table->timestamps();
            $table->unique(['workspace_id', 'user_id', 'date']);
            $table->index(['workspace_id', 'date']);
        });

        Schema::table('workspaces', function (Blueprint $table) {
            $table->foreignId('leave_approver_id')->nullable()->constrained('users')->nullOnDelete();
        });
        Schema::table('workspace_members', function (Blueprint $table) {
            $table->foreignId('leave_approver_id')->nullable()->constrained('users')->nullOnDelete();
        });
    }

    public function down(): void
    {
        Schema::table('workspace_members', fn (Blueprint $table) => $table->dropConstrainedForeignId('leave_approver_id'));
        Schema::table('workspaces', fn (Blueprint $table) => $table->dropConstrainedForeignId('leave_approver_id'));
        Schema::dropIfExists('leave_days');
        Schema::dropIfExists('leave_requests');
        Schema::dropIfExists('leave_quotas');
        Schema::dropIfExists('leave_types');
    }
};
