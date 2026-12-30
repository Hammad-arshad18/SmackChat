<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /** A document can wait for someone to approve it. What is there already was never asked about, so it is approved. */
    public function up(): void
    {
        Schema::table('employee_documents', function (Blueprint $table) {
            $table->string('status', 10)->default('approved');
            $table->foreignId('decided_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamp('decided_at')->nullable();
            $table->index(['workspace_id', 'status']);
        });
    }

    public function down(): void
    {
        Schema::table('employee_documents', function (Blueprint $table) {
            $table->dropIndex(['workspace_id', 'status']);
            $table->dropConstrainedForeignId('decided_by');
            $table->dropColumn(['status', 'decided_at']);
        });
    }
};
