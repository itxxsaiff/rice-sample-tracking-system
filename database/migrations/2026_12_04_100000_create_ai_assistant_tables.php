<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * AI Business Assistant (new tables only; no existing table is touched).
 *  - ai_conversations / ai_messages: each user's chats (deletable by the user),
 *  - ai_actions:    record changes the assistant proposed, waiting for the user's Confirm,
 *  - ai_audit_logs: permanent log of every change made through the assistant,
 *  - ai_usage_logs: tokens and estimated cost of every OpenAI call (kept when a chat is deleted).
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('ai_conversations', function (Blueprint $table) {
            $table->id();
            $table->uuid('uuid')->unique();
            $table->foreignId('user_id')->constrained()->cascadeOnDelete();
            $table->string('title', 120)->nullable();
            // Older messages folded into a short summary to keep requests small.
            $table->text('summary')->nullable();
            $table->unsignedBigInteger('summarized_until_id')->nullable();
            $table->timestamp('last_message_at')->nullable();
            $table->timestamps();

            $table->index(['user_id', 'last_message_at']);
        });

        Schema::create('ai_messages', function (Blueprint $table) {
            $table->id();
            $table->foreignId('ai_conversation_id')->constrained()->cascadeOnDelete();
            $table->string('role', 20); // user | assistant
            $table->text('content');
            // Links, PDF attachments, action cards, errors shown with the message.
            $table->json('meta')->nullable();
            // Sent by the browser with each message so a retry never runs twice.
            $table->uuid('client_id')->nullable();
            $table->timestamp('created_at')->useCurrent();

            $table->unique(['ai_conversation_id', 'client_id']);
        });

        Schema::create('ai_actions', function (Blueprint $table) {
            $table->id();
            $table->uuid('uuid')->unique();
            $table->foreignId('ai_conversation_id')->constrained()->cascadeOnDelete();
            $table->foreignId('user_id')->constrained()->cascadeOnDelete();
            $table->string('tool', 50);
            $table->json('arguments');
            $table->string('fingerprint', 64)->index(); // same tool + same details
            $table->string('title', 150);
            $table->json('summary');
            $table->string('status', 20)->default('pending')->index(); // pending | done | cancelled | failed | expired
            $table->json('result')->nullable();
            $table->text('error')->nullable();
            $table->timestamp('expires_at')->nullable();
            $table->timestamp('executed_at')->nullable();
            $table->timestamps();
        });

        Schema::create('ai_audit_logs', function (Blueprint $table) {
            $table->id();
            $table->foreignId('user_id')->nullable()->constrained()->nullOnDelete();
            $table->foreignId('ai_conversation_id')->nullable()->constrained()->nullOnDelete();
            $table->foreignId('ai_action_id')->nullable()->constrained()->nullOnDelete();
            $table->string('operation', 50);
            $table->string('subject_type', 30)->nullable();
            $table->unsignedBigInteger('subject_id')->nullable();
            $table->string('reference', 60)->nullable();
            $table->json('details')->nullable();
            $table->string('ip_address', 45)->nullable();
            $table->timestamp('created_at')->useCurrent()->index();

            $table->index(['subject_type', 'subject_id']);
        });

        Schema::create('ai_usage_logs', function (Blueprint $table) {
            $table->id();
            $table->foreignId('user_id')->nullable()->constrained()->nullOnDelete();
            $table->foreignId('ai_conversation_id')->nullable()->constrained()->nullOnDelete();
            $table->string('model', 60);
            $table->string('purpose', 20)->default('chat'); // chat | summary
            $table->unsignedInteger('input_tokens')->default(0);
            $table->unsignedInteger('cached_tokens')->default(0);
            $table->unsignedInteger('output_tokens')->default(0);
            $table->unsignedInteger('reasoning_tokens')->default(0);
            $table->decimal('cost_usd', 12, 6)->default(0);
            $table->timestamp('created_at')->useCurrent()->index();

            $table->index(['user_id', 'created_at']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('ai_usage_logs');
        Schema::dropIfExists('ai_audit_logs');
        Schema::dropIfExists('ai_actions');
        Schema::dropIfExists('ai_messages');
        Schema::dropIfExists('ai_conversations');
    }
};
