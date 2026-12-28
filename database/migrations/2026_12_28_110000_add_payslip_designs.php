<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        // A company's letterhead and how its payslips are laid out on it: one in use at most, and one being made.
        Schema::create('payslip_designs', function (Blueprint $table) {
            $table->id();
            $table->foreignId('workspace_id')->constrained()->cascadeOnDelete();
            $table->boolean('active')->default(false);
            $table->string('disk', 40);
            $table->string('path');
            $table->string('paper', 8);
            // What of the page is empty, as this server measured it. Null when it could not tell.
            $table->json('measured')->nullable();
            $table->json('design');
            $table->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();
            $table->index(['workspace_id', 'active']);
            $table->index('disk');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('payslip_designs');
    }
};
