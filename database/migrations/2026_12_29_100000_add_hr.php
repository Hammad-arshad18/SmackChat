<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/** HR management: which parts of it a company uses, people who leave, letters, and which expiries were told. */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('hr_settings', function (Blueprint $table) {
            $table->id();
            $table->foreignId('workspace_id')->unique()->constrained()->cascadeOnDelete();
            $table->boolean('enabled')->default(false);
            // The parts that are on. They count only while `enabled` is.
            $table->json('features');
            $table->json('remind_days')->nullable();
            $table->boolean('remind_people')->default(true);
            $table->json('checklist')->nullable();
            $table->string('letter_prefix', 30)->default('HR-');
            $table->unsignedInteger('next_letter')->default(1);
            // Whether the first templates were made, so a company that deletes them all does not get them back.
            $table->boolean('templates_made')->default(false);
            $table->timestamps();
        });

        Schema::create('departures', function (Blueprint $table) {
            $table->id();
            $table->foreignId('workspace_id')->constrained()->cascadeOnDelete();
            $table->foreignId('user_id')->constrained()->cascadeOnDelete();
            $table->string('status', 12)->default('open');
            $table->string('reason', 20);
            $table->date('notice_on')->nullable();
            $table->date('last_day');
            // The official end can be another day than the last one worked.
            $table->date('ended_on')->nullable();
            $table->date('visa_cancelled_on')->nullable();
            $table->text('note')->nullable(); // Encrypted.
            $table->foreignId('started_by')->nullable()->constrained('users')->nullOnDelete();
            $table->foreignId('finished_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamp('finished_at')->nullable();
            $table->timestamps();
            $table->index(['workspace_id', 'status']);
        });

        Schema::create('departure_tasks', function (Blueprint $table) {
            $table->id();
            $table->foreignId('departure_id')->constrained()->cascadeOnDelete();
            $table->string('title', 160);
            $table->timestamp('done_at')->nullable();
            $table->foreignId('done_by')->nullable()->constrained('users')->nullOnDelete();
            $table->string('done_name', 120)->nullable();
        });

        Schema::create('letter_templates', function (Blueprint $table) {
            $table->id();
            $table->foreignId('workspace_id')->constrained()->cascadeOnDelete();
            $table->string('name', 80);
            $table->text('body');
            // People may ask for one themselves.
            $table->boolean('on_request')->default(false);
            $table->timestamps();
        });

        Schema::create('letters', function (Blueprint $table) {
            $table->id();
            $table->foreignId('workspace_id')->constrained()->cascadeOnDelete();
            $table->foreignId('user_id')->constrained()->cascadeOnDelete();
            $table->foreignId('letter_template_id')->nullable()->constrained()->nullOnDelete();
            $table->string('status', 12)->default('pending');
            // Given when it is issued.
            $table->string('number', 40)->nullable();
            $table->string('name', 80);
            $table->string('addressed_to', 160)->nullable();
            // Encrypted: what it is for, the letter itself, and why it was declined.
            $table->text('purpose')->nullable();
            $table->text('body')->nullable();
            $table->text('decision_note')->nullable();
            $table->boolean('has_pay')->default(false);
            // Whether the person it is about can open it.
            $table->boolean('shared')->default(true);
            $table->foreignId('requested_by')->nullable()->constrained('users')->nullOnDelete();
            $table->foreignId('decided_by')->nullable()->constrained('users')->nullOnDelete();
            $table->string('signer_name', 120)->nullable();
            $table->string('signer_title', 80)->nullable();
            $table->string('code', 14)->nullable();
            $table->timestamp('decided_at')->nullable();
            $table->timestamps();
            $table->unique(['workspace_id', 'number']);
            $table->index(['workspace_id', 'status']);
        });

        Schema::create('expiry_reminders', function (Blueprint $table) {
            $table->id();
            $table->foreignId('workspace_id')->constrained()->cascadeOnDelete();
            $table->foreignId('user_id')->constrained()->cascadeOnDelete();
            // A date of the employee record, or `document:{id}`.
            $table->string('source', 40);
            $table->date('expires_on');
            $table->unsignedSmallInteger('days');
            $table->timestamp('created_at')->nullable();
            // A new date is a new reminder.
            $table->unique(['workspace_id', 'user_id', 'source', 'expires_on', 'days'], 'expiry_reminders_once');
        });

        Schema::table('employee_records', function (Blueprint $table) {
            $table->date('left_on')->nullable()->after('contract_ends_on');
        });
    }

    public function down(): void
    {
        Schema::table('employee_records', fn (Blueprint $table) => $table->dropColumn('left_on'));

        foreach (['expiry_reminders', 'letters', 'letter_templates', 'departure_tasks', 'departures', 'hr_settings'] as $table) {
            Schema::dropIfExists($table);
        }
    }
};
