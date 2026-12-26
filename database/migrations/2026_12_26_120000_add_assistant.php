<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        // The company's AI assistant: whether it is on, whose model answers, and the company's own API keys.
        Schema::create('assistant_settings', function (Blueprint $table) {
            $table->id();
            $table->foreignId('workspace_id')->unique()->constrained()->cascadeOnDelete();
            $table->boolean('enabled')->default(false);
            $table->string('provider', 20);
            $table->string('model', 60);
            $table->unsignedSmallInteger('daily_messages');
            // One key for each provider. Encrypted by the model.
            $table->text('api_keys')->nullable();
            $table->timestamps();
        });

        // A conversation belongs to one person. Nobody else can open it, the owner included.
        Schema::create('assistant_conversations', function (Blueprint $table) {
            $table->id();
            $table->foreignId('workspace_id')->constrained()->cascadeOnDelete();
            $table->foreignId('user_id')->constrained()->cascadeOnDelete();
            // Encrypted by the model, like everything below that someone wrote.
            $table->text('title');
            $table->timestamps();
            $table->index(['workspace_id', 'user_id', 'updated_at'], 'assistant_conversations_recent');
            $table->index('updated_at');
        });

        Schema::create('assistant_messages', function (Blueprint $table) {
            $table->id();
            $table->foreignId('assistant_conversation_id')->constrained()->cascadeOnDelete();
            $table->string('role', 12);
            $table->string('status', 12);
            $table->longText('body');
            // What was looked up for the answer, in words.
            $table->text('steps')->nullable();
            $table->string('model', 60)->nullable();
            $table->timestamps();
        });

        // What the assistant suggested. It changes nothing until the person confirms it.
        Schema::create('assistant_actions', function (Blueprint $table) {
            $table->id();
            $table->foreignId('assistant_message_id')->constrained()->cascadeOnDelete();
            $table->string('type', 30);
            $table->string('status', 12);
            $table->longText('details');
            $table->text('result')->nullable();
            $table->timestamp('expires_at');
            $table->timestamps();
        });

        // Kept apart from the conversations, so deleting one does not give messages back.
        Schema::create('assistant_usage', function (Blueprint $table) {
            $table->id();
            $table->foreignId('workspace_id')->constrained()->cascadeOnDelete();
            $table->foreignId('user_id')->constrained()->cascadeOnDelete();
            $table->date('day');
            $table->unsignedInteger('messages')->default(0);
            $table->unsignedBigInteger('input_tokens')->default(0);
            $table->unsignedBigInteger('output_tokens')->default(0);
            $table->timestamps();
            $table->unique(['workspace_id', 'user_id', 'day']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('assistant_usage');
        Schema::dropIfExists('assistant_actions');
        Schema::dropIfExists('assistant_messages');
        Schema::dropIfExists('assistant_conversations');
        Schema::dropIfExists('assistant_settings');
    }
};
