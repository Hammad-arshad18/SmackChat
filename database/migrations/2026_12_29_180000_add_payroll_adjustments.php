<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/** Deductions a company agreed to make smaller, and the day of something that was added by hand. */
return new class extends Migration
{
    public function up(): void
    {
        // Rows are added, never changed: the newest one of a line counts, and the others are its history.
        Schema::create('payroll_adjustments', function (Blueprint $table) {
            $table->id();
            $table->foreignId('payroll_id')->constrained()->cascadeOnDelete();
            $table->foreignId('user_id')->constrained()->cascadeOnDelete();
            // The key of the line, such as `late` or `item-3`.
            $table->string('line', 40);
            $table->text('label');
            $table->string('currency', 3);
            // What it was worked out as at that moment.
            $table->text('was');
            // What is taken instead. Null: all of it again.
            $table->text('amount')->nullable();
            $table->text('reason')->nullable();
            $table->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();
            $table->index(['payroll_id', 'user_id']);
        });

        Schema::table('payroll_entries', fn (Blueprint $table) => $table->date('happened_on')->nullable()->after('note'));
    }

    public function down(): void
    {
        Schema::table('payroll_entries', fn (Blueprint $table) => $table->dropColumn('happened_on'));
        Schema::dropIfExists('payroll_adjustments');
    }
};
