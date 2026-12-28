<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        // What the bell shows one person. The words are those of the push, so nothing private is in here.
        Schema::create('notices', function (Blueprint $table) {
            $table->id();
            $table->foreignId('workspace_id')->constrained()->cascadeOnDelete();
            $table->foreignId('user_id')->constrained()->cascadeOnDelete();
            $table->string('type', 20);
            $table->string('body');
            $table->string('url');
            // What it is about. A new one about the same thing replaces it.
            $table->string('tag', 80);
            $table->timestamp('read_at')->nullable();
            $table->timestamps();
            $table->index(['user_id', 'workspace_id', 'id']);
            $table->index(['workspace_id', 'tag']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('notices');
    }
};
