<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        // Office hours for a while, such as shorter ones in Ramadan. Outside of it the workspace's own apply.
        Schema::create('special_hours', function (Blueprint $table) {
            $table->id();
            $table->foreignId('workspace_id')->constrained()->cascadeOnDelete();
            $table->string('name', 80);
            $table->date('starts_on');
            $table->date('ends_on');
            $table->string('work_start', 8);
            $table->string('work_end', 8);
            $table->unsignedSmallInteger('break_allowance_minutes')->default(0);
            $table->timestamps();
            $table->index(['workspace_id', 'starts_on']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('special_hours');
    }
};
