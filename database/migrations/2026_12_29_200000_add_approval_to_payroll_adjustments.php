<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/** Taking less, or removing a deduction, waits for someone else to approve it. */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('payroll_adjustments', function (Blueprint $table) {
            // What was agreed on before there was an approval counts already.
            $table->string('status', 10)->default('approved')->after('reason');
            // A deduction added by hand that goes away altogether, not only down to nothing.
            $table->boolean('removes')->default(false)->after('amount');
            $table->foreignId('decided_by')->nullable()->after('created_by')->constrained('users')->nullOnDelete();
            $table->timestamp('decided_at')->nullable()->after('decided_by');
            $table->text('note')->nullable()->after('decided_at');
        });
    }

    public function down(): void
    {
        Schema::table('payroll_adjustments', function (Blueprint $table) {
            $table->dropConstrainedForeignId('decided_by');
            $table->dropColumn(['status', 'removes', 'decided_at', 'note']);
        });
    }
};
