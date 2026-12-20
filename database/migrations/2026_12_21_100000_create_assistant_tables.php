<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Conversations with the Claude assistant.
 *
 * assistant_messages holds each turn exactly as the Messages API takes it, so
 * a conversation is replayed to the API without being rebuilt: the content
 * column is the API's own content (a string or a list of blocks, thinking
 * signatures included). assistant_actions holds the changes Claude asked to
 * make, which wait for the user before anything happens.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('assistant_conversations', function (Blueprint $table) {
            $table->id();
            $table->foreignId('user_id')->constrained()->cascadeOnDelete();
            $table->string('title')->nullable();
            $table->string('status', 32)->default('idle');
            $table->text('error')->nullable();
            $table->timestamps();

            $table->index(['user_id', 'updated_at']);
        });

        Schema::create('assistant_messages', function (Blueprint $table) {
            $table->id();
            $table->foreignId('assistant_conversation_id')->constrained()->cascadeOnDelete();
            $table->string('role', 16);
            $table->json('content');
            $table->string('stop_reason', 48)->nullable();
            $table->unsignedInteger('input_tokens')->nullable();
            $table->unsignedInteger('output_tokens')->nullable();
            $table->timestamps();
        });

        Schema::create('assistant_actions', function (Blueprint $table) {
            $table->id();
            $table->foreignId('assistant_conversation_id')->constrained()->cascadeOnDelete();
            $table->foreignId('assistant_message_id')->constrained()->cascadeOnDelete();
            $table->string('tool_use_id');
            $table->string('tool', 64);
            $table->json('input');
            $table->text('summary');
            $table->string('status', 16)->default('pending');
            $table->text('result')->nullable();
            $table->timestamps();

            $table->unique(['assistant_conversation_id', 'tool_use_id']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('assistant_actions');
        Schema::dropIfExists('assistant_messages');
        Schema::dropIfExists('assistant_conversations');
    }
};
