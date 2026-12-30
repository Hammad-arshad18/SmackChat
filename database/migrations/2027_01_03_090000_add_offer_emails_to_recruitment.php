<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('job_applications', function (Blueprint $table) {
            // The SHA-256 of the link in the offer email. The link itself is kept nowhere. Null: no link answers.
            $table->string('offer_token', 64)->nullable()->unique()->after('offer_basis');
            $table->timestamp('offer_sent_at')->nullable()->after('offer_token');
            $table->foreignId('offer_sent_by')->nullable()->after('offer_sent_at')->constrained('users')->nullOnDelete();
            // The last day the candidate can answer from the email.
            $table->date('offer_answer_by')->nullable()->after('offer_sent_by');
            // When the candidate answered themself, from the email. Null when a recruiter noted the answer.
            $table->timestamp('offer_answered_at')->nullable()->after('offer_answer_by');
        });

        Schema::table('candidate_files', function (Blueprint $table) {
            // An offer letter belongs to one application. Other files are the candidate's.
            $table->foreignId('job_application_id')->nullable()->after('candidate_id')->constrained()->nullOnDelete();
        });
    }

    public function down(): void
    {
        Schema::table('candidate_files', fn (Blueprint $table) => $table->dropConstrainedForeignId('job_application_id'));
        Schema::table('job_applications', function (Blueprint $table) {
            $table->dropConstrainedForeignId('offer_sent_by');
            $table->dropUnique(['offer_token']);
            $table->dropColumn(['offer_token', 'offer_sent_at', 'offer_answer_by', 'offer_answered_at']);
        });
    }
};
