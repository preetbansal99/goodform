<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('social_contacts', function (Blueprint $table): void {
            $table->uuid('id')->primary();
            $table->foreignUuid('workspace_id')->constrained()->cascadeOnDelete();
            $table->string('platform', 32);
            $table->string('external_id', 191);
            $table->string('handle', 191)->nullable();
            $table->string('display_name', 191)->nullable();
            $table->string('country_code', 8)->nullable();
            $table->json('tags')->nullable();
            $table->timestamps();

            $table->unique(['workspace_id', 'platform', 'external_id']);
        });

        Schema::create('inbox_conversations', function (Blueprint $table): void {
            $table->uuid('id')->primary();
            $table->foreignUuid('workspace_id')->constrained()->cascadeOnDelete();
            $table->foreignUuid('social_account_id')->nullable()->constrained()->nullOnDelete();
            $table->foreignUuid('social_contact_id')->nullable()->constrained('social_contacts')->nullOnDelete();
            $table->string('platform', 32);
            $table->string('channel_type', 32)->default('comment'); // comment | dm | story_mention
            $table->string('external_thread_id', 191);
            $table->string('status', 32)->default('open'); // open | snoozed | closed
            $table->timestamp('last_inbound_at')->nullable();
            $table->boolean('private_reply_sent')->default(false);
            $table->text('ai_suggested_reply')->nullable();
            $table->timestamps();

            $table->unique(['workspace_id', 'platform', 'external_thread_id']);
            $table->index(['workspace_id', 'status']);
        });

        Schema::create('inbox_messages', function (Blueprint $table): void {
            $table->uuid('id')->primary();
            $table->foreignUuid('workspace_id')->constrained()->cascadeOnDelete();
            $table->foreignUuid('inbox_conversation_id')->constrained('inbox_conversations')->cascadeOnDelete();
            $table->string('direction', 16); // inbound | outbound
            $table->string('delivery_kind', 32)->default('dm'); // comment | private_reply | dm
            $table->text('body');
            $table->boolean('human_approved')->default(false);
            $table->foreignUuid('approved_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamp('sent_at')->nullable();
            $table->timestamps();

            $table->index(['workspace_id', 'inbox_conversation_id']);
        });

        Schema::create('dm_automation_rules', function (Blueprint $table): void {
            $table->uuid('id')->primary();
            $table->foreignUuid('workspace_id')->constrained()->cascadeOnDelete();
            $table->string('name', 120);
            $table->string('platform', 32)->default('instagram');
            $table->string('trigger_event', 32)->default('comment_keyword'); // comment_keyword | story_mention
            $table->json('keywords');
            $table->text('reply_template');
            $table->unsignedSmallInteger('hourly_cap')->default(250);
            $table->boolean('require_human_approval')->default(true);
            $table->boolean('active')->default(true);
            $table->timestamps();

            $table->index(['workspace_id', 'platform', 'active']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('dm_automation_rules');
        Schema::dropIfExists('inbox_messages');
        Schema::dropIfExists('inbox_conversations');
        Schema::dropIfExists('social_contacts');
    }
};
