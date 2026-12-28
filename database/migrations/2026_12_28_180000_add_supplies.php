<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('supply_settings', function (Blueprint $table) {
            $table->id();
            $table->foreignId('workspace_id')->unique()->constrained()->cascadeOnDelete();
            $table->boolean('enabled')->default(false);
            // Null: the owner approves.
            $table->foreignId('approver_id')->nullable()->constrained('users')->nullOnDelete();
            $table->string('prefix', 30)->default('SR-');
            $table->unsignedInteger('next_number')->default(1);
            $table->boolean('cashier')->default(true);
            $table->string('currency', 3)->default('USD');
            $table->json('usual_items')->nullable();
            $table->timestamps();
        });

        Schema::create('supply_requests', function (Blueprint $table) {
            $table->id();
            $table->foreignId('workspace_id')->constrained()->cascadeOnDelete();
            // As it was printed: a new prefix changes nothing on older requests.
            $table->string('number', 40);
            $table->string('status', 12)->default('pending');
            // Each name stays beside the account, or the paper would lose it when the account is deleted.
            $table->foreignId('user_id')->nullable()->constrained()->nullOnDelete();
            $table->string('requester_name', 120);
            $table->string('department', 80)->nullable();
            $table->string('employee_number', 40)->nullable();
            $table->date('requested_on');
            $table->foreignId('decided_by')->nullable()->constrained('users')->nullOnDelete();
            $table->string('decider_name', 120)->nullable();
            $table->string('decider_title', 80)->nullable();
            $table->timestamp('decided_at')->nullable();
            $table->string('decision_note', 500)->nullable();
            $table->string('approval_code', 14)->nullable();
            $table->foreignId('released_by')->nullable()->constrained('users')->nullOnDelete();
            $table->string('cashier_name', 120)->nullable();
            // In the currency's smallest unit, like every amount here.
            $table->unsignedBigInteger('amount')->nullable();
            $table->string('currency', 3)->nullable();
            $table->timestamp('released_at')->nullable();
            $table->foreignId('issued_by')->nullable()->constrained('users')->nullOnDelete();
            $table->string('issuer_name', 120)->nullable();
            $table->timestamp('issued_at')->nullable();
            $table->string('receiver_name', 120)->nullable();
            $table->timestamp('received_at')->nullable();
            $table->timestamp('cancelled_at')->nullable();
            $table->timestamps();
            $table->unique(['workspace_id', 'number']);
            $table->index(['workspace_id', 'status']);
        });

        Schema::create('supply_request_items', function (Blueprint $table) {
            $table->id();
            $table->foreignId('supply_request_id')->constrained()->cascadeOnDelete();
            $table->string('name', 120);
            $table->unsignedInteger('quantity')->nullable();
            $table->string('urgency', 8)->nullable();
            $table->string('remarks', 200)->nullable();
        });
    }

    public function down(): void
    {
        foreach (['supply_request_items', 'supply_requests', 'supply_settings'] as $table) {
            Schema::dropIfExists($table);
        }
    }
};
