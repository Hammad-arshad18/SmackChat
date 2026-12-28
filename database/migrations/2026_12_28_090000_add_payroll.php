<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/** Everything that says what someone earns, and where it is paid, is encrypted by the models. */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('payroll_settings', function (Blueprint $table) {
            $table->id();
            $table->foreignId('workspace_id')->unique()->constrained()->cascadeOnDelete();
            $table->boolean('enabled')->default(false);
            $table->string('currency', 3)->default('USD');
            $table->json('rules')->nullable();
            $table->timestamps();
        });

        Schema::create('pay_schedules', function (Blueprint $table) {
            $table->id();
            $table->foreignId('workspace_id')->constrained()->cascadeOnDelete();
            $table->string('name', 80);
            $table->string('frequency', 12);
            // Monthly: the day a period starts on.
            $table->unsignedTinyInteger('start_day')->default(1);
            // Weekly and every two weeks: a day some period starts on.
            $table->date('anchor')->nullable();
            // Payday, counted from the last day of the period.
            $table->smallInteger('pay_after_days')->default(0);
            $table->boolean('active')->default(true);
            $table->timestamps();
        });

        Schema::create('pay_items', function (Blueprint $table) {
            $table->id();
            $table->foreignId('workspace_id')->constrained()->cascadeOnDelete();
            $table->string('name', 80);
            $table->string('kind', 12);
            $table->string('method', 12);
            $table->json('config');
            // Off: only for people who have it in their own pay.
            $table->boolean('everyone')->default(false);
            $table->date('starts_on')->nullable();
            $table->date('ends_on')->nullable();
            $table->string('code', 40)->nullable();
            $table->unsignedSmallInteger('position')->default(0);
            $table->boolean('active')->default(true);
            $table->timestamps();
        });

        // What someone earns from a date on. A raise is a new row, so what applied before stays known.
        Schema::create('pay_terms', function (Blueprint $table) {
            $table->id();
            $table->foreignId('workspace_id')->constrained()->cascadeOnDelete();
            $table->foreignId('user_id')->constrained()->cascadeOnDelete();
            $table->foreignId('pay_schedule_id')->constrained()->cascadeOnDelete();
            $table->date('effective_from');
            $table->string('currency', 3);
            $table->string('basis', 10);
            $table->text('amount');
            $table->text('items')->nullable();
            $table->boolean('earns_overtime')->default(true);
            $table->boolean('follows_attendance')->default(true);
            $table->text('note')->nullable();
            $table->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();
            $table->unique(['workspace_id', 'user_id', 'effective_from']);
        });

        Schema::create('pay_accounts', function (Blueprint $table) {
            $table->id();
            $table->foreignId('workspace_id')->constrained()->cascadeOnDelete();
            $table->foreignId('user_id')->constrained()->cascadeOnDelete();
            $table->string('method', 10);
            $table->text('details')->nullable();
            // The day they left. A final settlement starts from it.
            $table->date('left_on')->nullable();
            $table->foreignId('updated_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamp('changed_at')->nullable();
            $table->timestamps();
            $table->unique(['workspace_id', 'user_id']);
        });

        Schema::create('payrolls', function (Blueprint $table) {
            $table->id();
            $table->foreignId('workspace_id')->constrained()->cascadeOnDelete();
            $table->foreignId('pay_schedule_id')->nullable()->constrained()->nullOnDelete();
            $table->string('kind', 12);
            $table->string('name', 120);
            $table->date('period_from');
            $table->date('period_to');
            $table->date('pay_on');
            $table->string('status', 12);
            $table->unsignedInteger('version')->default(1);
            $table->string('currency', 3);
            $table->json('rates')->nullable();
            // Only for the pay of someone who leaves: since when they worked here, and leave to pay out.
            $table->json('options')->nullable();
            // The rules and pay items it was worked out with, fixed when it is submitted.
            $table->longText('frozen')->nullable();
            $table->text('note')->nullable();
            $table->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
            $table->foreignId('submitted_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamp('submitted_at')->nullable();
            $table->foreignId('approved_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamp('approved_at')->nullable();
            $table->timestamp('released_at')->nullable();
            $table->timestamp('paid_at')->nullable();
            $table->timestamp('calculated_at')->nullable();
            $table->timestamps();
            $table->index(['workspace_id', 'status', 'period_to']);
        });

        Schema::create('payslips', function (Blueprint $table) {
            $table->id();
            $table->foreignId('payroll_id')->constrained()->cascadeOnDelete();
            $table->foreignId('workspace_id')->constrained()->cascadeOnDelete();
            // Null once the account is deleted. The company keeps what it paid.
            $table->foreignId('user_id')->nullable()->constrained()->nullOnDelete();
            $table->string('name');
            $table->string('status', 10)->default('included');
            $table->string('currency', 3);
            $table->longText('figures');
            $table->text('account')->nullable();
            $table->date('paid_on')->nullable();
            $table->text('paid_reference')->nullable();
            $table->timestamp('seen_at')->nullable();
            $table->timestamps();
            $table->unique(['payroll_id', 'user_id']);
            $table->index(['workspace_id', 'user_id']);
        });

        // Something added to one payroll for one person: a bonus, a commission, a correction.
        Schema::create('payroll_entries', function (Blueprint $table) {
            $table->id();
            $table->foreignId('payroll_id')->constrained()->cascadeOnDelete();
            $table->foreignId('user_id')->constrained()->cascadeOnDelete();
            $table->foreignId('pay_item_id')->nullable()->constrained()->nullOnDelete();
            $table->string('kind', 12);
            $table->text('label');
            $table->text('amount');
            $table->decimal('quantity', 10, 2)->nullable();
            $table->boolean('taxable')->default(true);
            $table->text('note')->nullable();
            $table->foreignId('corrects_payslip_id')->nullable()->constrained('payslips')->nullOnDelete();
            $table->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();
        });

        Schema::create('pay_loans', function (Blueprint $table) {
            $table->id();
            $table->foreignId('workspace_id')->constrained()->cascadeOnDelete();
            $table->foreignId('user_id')->constrained()->cascadeOnDelete();
            $table->string('kind', 10);
            $table->string('status', 12);
            $table->string('currency', 3);
            $table->text('amount');
            $table->unsignedSmallInteger('installments')->default(1);
            // The first period it is taken back from.
            $table->date('starts_on')->nullable();
            // Handed over with a payslip, or outside of payroll.
            $table->boolean('with_payroll')->default(true);
            $table->text('reason')->nullable();
            $table->text('note')->nullable();
            $table->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
            $table->foreignId('decided_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamp('decided_at')->nullable();
            $table->timestamps();
            $table->index(['workspace_id', 'user_id', 'status']);
        });

        Schema::create('pay_loan_payments', function (Blueprint $table) {
            $table->id();
            $table->foreignId('pay_loan_id')->constrained()->cascadeOnDelete();
            $table->foreignId('payslip_id')->nullable()->constrained()->cascadeOnDelete();
            // `out` is handed over, `back` is returned.
            $table->string('direction', 4);
            $table->text('amount');
            $table->date('happened_on');
            $table->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();
        });

        Schema::create('expense_claims', function (Blueprint $table) {
            $table->id();
            $table->foreignId('workspace_id')->constrained()->cascadeOnDelete();
            $table->foreignId('user_id')->constrained()->cascadeOnDelete();
            $table->string('category', 60);
            $table->date('spent_on');
            $table->string('status', 12);
            $table->string('currency', 3);
            $table->text('amount');
            $table->text('description')->nullable();
            $table->text('note')->nullable();
            $table->string('disk', 40)->nullable();
            $table->string('path')->nullable();
            $table->string('extension', 8)->nullable();
            $table->unsignedInteger('size')->nullable();
            $table->foreignId('payslip_id')->nullable()->constrained()->nullOnDelete();
            $table->foreignId('decided_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamp('decided_at')->nullable();
            $table->timestamps();
            $table->index(['workspace_id', 'user_id', 'status']);
            $table->index('disk');
        });
    }

    public function down(): void
    {
        foreach (['expense_claims', 'pay_loan_payments', 'pay_loans', 'payroll_entries', 'payslips', 'payrolls', 'pay_accounts', 'pay_terms', 'pay_items', 'pay_schedules', 'payroll_settings'] as $table) {
            Schema::dropIfExists($table);
        }
    }
};
