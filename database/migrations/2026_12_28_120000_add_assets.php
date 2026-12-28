<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('asset_settings', function (Blueprint $table) {
            $table->id();
            $table->foreignId('workspace_id')->unique()->constrained()->cascadeOnDelete();
            $table->boolean('enabled')->default(false);
            $table->string('currency', 3)->default('USD');
            $table->timestamps();
        });

        Schema::create('assets', function (Blueprint $table) {
            $table->id();
            $table->foreignId('workspace_id')->constrained()->cascadeOnDelete();
            $table->string('tag', 40);
            $table->string('name', 120);
            $table->string('category', 60)->nullable();
            $table->string('serial', 120)->nullable();
            $table->string('supplier', 120)->nullable();
            // In the currency's smallest unit, like every amount here.
            $table->unsignedBigInteger('price')->nullable();
            $table->string('currency', 3)->nullable();
            $table->date('bought_on')->nullable();
            $table->date('warranty_until')->nullable();
            $table->string('note', 1000)->nullable();
            $table->string('status', 12)->default('stock');
            // Where it belongs, also while someone uses it.
            $table->foreignId('office_id')->nullable()->constrained()->nullOnDelete();
            // Who has it. The name stays when the account is deleted, or nobody would know whom to ask.
            $table->foreignId('user_id')->nullable()->constrained()->nullOnDelete();
            $table->string('holder_name', 120)->nullable();
            $table->date('held_since')->nullable();
            $table->string('problem', 500)->nullable();
            $table->string('retired_reason', 12)->nullable();
            $table->date('retired_on')->nullable();
            $table->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();
            $table->unique(['workspace_id', 'tag']);
            $table->index(['workspace_id', 'status']);
        });

        Schema::create('gate_passes', function (Blueprint $table) {
            $table->id();
            $table->foreignId('workspace_id')->constrained()->cascadeOnDelete();
            $table->unsignedInteger('number');
            $table->string('reason', 12);
            $table->string('destination', 120);
            $table->foreignId('to_office_id')->nullable()->constrained('offices')->nullOnDelete();
            $table->string('contact', 120)->nullable();
            $table->string('phone', 40)->nullable();
            $table->string('carried_by', 120);
            $table->string('note', 1000)->nullable();
            $table->date('issued_on');
            $table->foreignId('issued_by')->nullable()->constrained('users')->nullOnDelete();
            $table->string('issuer_name', 120);
            $table->boolean('comes_back');
            $table->date('expected_on')->nullable();
            $table->timestamp('reminded_at')->nullable();
            $table->timestamp('closed_at')->nullable();
            $table->timestamp('cancelled_at')->nullable();
            $table->timestamps();
            $table->unique(['workspace_id', 'number']);
            $table->index(['closed_at', 'expected_on']);
        });

        Schema::create('gate_pass_items', function (Blueprint $table) {
            $table->id();
            $table->foreignId('gate_pass_id')->constrained()->cascadeOnDelete();
            $table->foreignId('asset_id')->constrained()->cascadeOnDelete();
            // Who had it when it left.
            $table->foreignId('user_id')->nullable()->constrained()->nullOnDelete();
            $table->string('holder_name', 120)->nullable();
            $table->date('settled_on')->nullable();
            $table->string('outcome', 12)->nullable();
            $table->unsignedBigInteger('cost')->nullable();
            $table->string('currency', 3)->nullable();
            $table->string('note', 500)->nullable();
            $table->unique(['gate_pass_id', 'asset_id']);
        });

        // What happened to an asset, and the follow-up notes of a gate pass. Rows are added, never changed.
        Schema::create('asset_events', function (Blueprint $table) {
            $table->id();
            $table->foreignId('workspace_id')->constrained()->cascadeOnDelete();
            $table->foreignId('asset_id')->nullable()->constrained()->cascadeOnDelete();
            $table->foreignId('gate_pass_id')->nullable()->constrained()->cascadeOnDelete();
            $table->string('type', 12);
            $table->date('happened_on');
            $table->foreignId('user_id')->nullable()->constrained()->nullOnDelete();
            $table->string('person_name', 120)->nullable();
            $table->string('place', 120)->nullable();
            $table->string('detail', 12)->nullable();
            $table->string('note', 1000)->nullable();
            $table->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
            $table->string('author_name', 120);
            $table->timestamps();
            $table->index(['asset_id', 'happened_on']);
        });

        Schema::create('asset_files', function (Blueprint $table) {
            $table->id();
            $table->foreignId('workspace_id')->constrained()->cascadeOnDelete();
            $table->foreignId('asset_id')->constrained()->cascadeOnDelete();
            $table->foreignId('uploaded_by')->nullable()->constrained('users')->nullOnDelete();
            $table->string('kind', 8);
            $table->string('disk', 40);
            $table->string('path');
            $table->string('original_name', 190);
            $table->string('extension', 8);
            $table->unsignedBigInteger('size');
            $table->timestamps();
        });
    }

    public function down(): void
    {
        foreach (['asset_files', 'asset_events', 'gate_pass_items', 'gate_passes', 'assets', 'asset_settings'] as $table) {
            Schema::dropIfExists($table);
        }
    }
};
