<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('recruitment_settings', function (Blueprint $table) {
            $table->id();
            $table->foreignId('workspace_id')->unique()->constrained()->cascadeOnDelete();
            $table->boolean('enabled')->default(false);
            // Months after the last thing that happened to a candidate who was not hired, until they are deleted. Null: never.
            $table->unsignedSmallInteger('keep_months')->nullable()->default(12);
            $table->boolean('email_candidates')->default(true);
            $table->string('currency', 3)->default('USD');
            $table->timestamps();
        });

        Schema::create('job_openings', function (Blueprint $table) {
            $table->id();
            $table->foreignId('workspace_id')->constrained()->cascadeOnDelete();
            $table->string('title', 120);
            $table->string('department', 80)->nullable();
            $table->foreignId('office_id')->nullable()->constrained()->nullOnDelete();
            $table->string('employment_type', 20)->nullable();
            $table->unsignedSmallInteger('positions')->default(1);
            $table->text('description')->nullable();
            $table->text('requirements')->nullable();
            $table->string('status', 12)->default('draft');
            $table->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
            $table->string('creator_name', 120);
            $table->date('opened_on')->nullable();
            $table->date('closed_on')->nullable();
            $table->timestamps();
            $table->index(['workspace_id', 'status']);
        });

        Schema::create('candidates', function (Blueprint $table) {
            $table->id();
            $table->foreignId('workspace_id')->constrained()->cascadeOnDelete();
            $table->string('name', 120);
            // Lower case. One profile for each address in a company.
            $table->string('email', 190)->nullable();
            $table->text('phone')->nullable();
            $table->string('location', 120)->nullable();
            $table->string('headline', 160)->nullable();
            $table->string('link', 300)->nullable();
            $table->string('source', 40)->nullable();
            $table->text('notes')->nullable();
            // The account they got when they were hired. They never see this profile.
            $table->foreignId('user_id')->nullable()->constrained()->nullOnDelete();
            $table->foreignId('added_by')->nullable()->constrained('users')->nullOnDelete();
            // When something last happened to them: the day the time until deletion counts from.
            $table->timestamp('touched_at')->nullable();
            $table->timestamps();
            $table->unique(['workspace_id', 'email']);
            $table->index(['workspace_id', 'name']);
        });

        Schema::create('candidate_files', function (Blueprint $table) {
            $table->id();
            $table->foreignId('workspace_id')->constrained()->cascadeOnDelete();
            // Whoever deletes a candidate tells FileStore about the files first.
            $table->foreignId('candidate_id')->constrained()->cascadeOnDelete();
            $table->foreignId('uploaded_by')->nullable()->constrained('users')->nullOnDelete();
            $table->string('kind', 8)->default('cv');
            $table->string('disk', 40);
            $table->string('path', 255);
            $table->string('original_name', 180);
            $table->string('extension', 8);
            $table->unsignedBigInteger('size');
            // What the CV says, as text, for screening. Encrypted.
            $table->longText('text')->nullable();
            $table->timestamps();
            $table->index(['workspace_id', 'disk']);
        });

        Schema::create('job_applications', function (Blueprint $table) {
            $table->id();
            $table->foreignId('workspace_id')->constrained()->cascadeOnDelete();
            $table->foreignId('job_opening_id')->constrained()->cascadeOnDelete();
            $table->foreignId('candidate_id')->constrained()->cascadeOnDelete();
            $table->string('stage', 12)->default('applied');
            // Where it was before it was rejected or withdrawn, to put it back.
            $table->string('stage_before', 12)->nullable();
            $table->timestamp('stage_changed_at')->nullable();
            $table->string('source', 40)->nullable();
            $table->text('reason')->nullable();
            $table->text('screening')->nullable();
            $table->timestamp('screened_at')->nullable();
            $table->string('offer_title', 80)->nullable();
            $table->date('offer_start_on')->nullable();
            $table->string('offer_status', 10)->nullable();
            // Encrypted, in the currency's smallest unit.
            $table->text('offer_amount')->nullable();
            $table->string('offer_currency', 3)->nullable();
            $table->string('offer_basis', 6)->nullable();
            // The invite that hiring sent. Revoking it deletes the row, and the application goes back to the offer.
            $table->foreignId('invitation_id')->nullable()->constrained()->nullOnDelete();
            $table->foreignId('hired_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamp('hired_at')->nullable();
            $table->timestamp('joined_at')->nullable();
            $table->foreignId('added_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();
            $table->unique(['job_opening_id', 'candidate_id']);
            $table->index(['workspace_id', 'stage']);
        });

        Schema::create('job_application_events', function (Blueprint $table) {
            $table->id();
            $table->foreignId('job_application_id')->constrained()->cascadeOnDelete();
            $table->string('type', 16);
            $table->string('stage', 12)->nullable();
            $table->text('note')->nullable();
            $table->foreignId('user_id')->nullable()->constrained()->nullOnDelete();
            $table->string('actor_name', 120)->nullable();
            $table->timestamp('created_at')->nullable();
        });

        Schema::create('interviews', function (Blueprint $table) {
            $table->id();
            $table->foreignId('workspace_id')->constrained()->cascadeOnDelete();
            $table->foreignId('job_application_id')->constrained()->cascadeOnDelete();
            $table->unsignedSmallInteger('round')->default(1);
            $table->timestamp('starts_at')->nullable();
            $table->unsignedSmallInteger('minutes')->default(45);
            $table->string('kind', 8)->default('video');
            $table->string('place', 300)->nullable();
            $table->string('status', 10)->default('scheduled');
            $table->text('note')->nullable();
            $table->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();
            $table->index(['workspace_id', 'status', 'starts_at']);
        });

        Schema::create('interview_panelists', function (Blueprint $table) {
            $table->id();
            $table->foreignId('interview_id')->constrained()->cascadeOnDelete();
            $table->foreignId('user_id')->constrained()->cascadeOnDelete();
            $table->unsignedTinyInteger('rating')->nullable();
            $table->text('feedback')->nullable();
            $table->timestamp('given_at')->nullable();
            $table->timestamps();
            $table->unique(['interview_id', 'user_id']);
        });
    }

    public function down(): void
    {
        foreach (['interview_panelists', 'interviews', 'job_application_events', 'job_applications', 'candidate_files', 'candidates', 'job_openings', 'recruitment_settings'] as $table) {
            Schema::dropIfExists($table);
        }
    }
};
