<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/** What a workspace keeps about each employee, and the documents that go with it. */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('employee_records', function (Blueprint $table) {
            $table->id();
            $table->foreignId('workspace_id')->constrained()->cascadeOnDelete();
            $table->foreignId('user_id')->constrained()->cascadeOnDelete();

            $table->string('employee_number', 40)->nullable();
            $table->string('department', 80)->nullable();
            $table->string('employment_type', 16)->nullable();
            $table->foreignId('manager_id')->nullable()->constrained('users')->nullOnDelete();
            $table->date('hired_on')->nullable();
            $table->date('probation_ends_on')->nullable();
            $table->date('contract_ends_on')->nullable();

            $table->string('legal_name', 160)->nullable();
            $table->date('date_of_birth')->nullable();
            $table->string('gender', 16)->nullable();
            $table->string('marital_status', 16)->nullable();
            $table->string('nationality', 80)->nullable();

            $table->string('phone', 40)->nullable();
            $table->string('personal_email', 190)->nullable();
            $table->text('address')->nullable(); // Encrypted.
            $table->string('emergency_name', 120)->nullable();
            $table->string('emergency_relation', 60)->nullable();
            $table->string('emergency_phone', 40)->nullable();

            // The numbers are encrypted, so they are text and cannot be searched.
            $table->text('national_id')->nullable();
            $table->date('national_id_expires_on')->nullable();
            $table->text('passport_number')->nullable();
            $table->date('passport_expires_on')->nullable();
            $table->text('visa_number')->nullable();
            $table->date('visa_expires_on')->nullable();

            $table->timestamps();
            $table->unique(['workspace_id', 'user_id']);
            $table->unique(['workspace_id', 'employee_number']);
        });

        Schema::create('employee_documents', function (Blueprint $table) {
            $table->id();
            $table->foreignId('workspace_id')->constrained()->cascadeOnDelete();
            $table->foreignId('user_id')->constrained()->cascadeOnDelete();
            $table->foreignId('uploaded_by')->nullable()->constrained('users')->nullOnDelete();
            $table->string('name', 120);
            $table->string('category', 24);
            $table->date('expires_on')->nullable();
            $table->string('path');
            $table->string('original_name', 180);
            $table->string('extension', 8);
            $table->unsignedBigInteger('size');
            $table->timestamps();
            $table->index(['workspace_id', 'user_id']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('employee_documents');
        Schema::dropIfExists('employee_records');
    }
};
