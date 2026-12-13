<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('approval_bot_deliveries', function (Blueprint $table): void {
            $table->uuid('id')->primary();
            $table->foreignUuid('workspace_id')->constrained()->cascadeOnDelete();
            $table->foreignUuid('post_id')->constrained()->cascadeOnDelete();
            $table->string('channel', 32); // slack | telegram | whatsapp
            $table->string('opaque_approval_id', 128)->unique();
            $table->unsignedInteger('bound_revision');
            $table->string('bound_content_hash', 64);
            $table->string('status', 32)->default('sent'); // sent | approved | rejected | expired | stale
            $table->string('actor_handle', 120)->nullable();
            $table->timestamp('expires_at');
            $table->timestamp('decided_at')->nullable();
            $table->timestamps();

            $table->index(['workspace_id', 'post_id']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('approval_bot_deliveries');
    }
};
