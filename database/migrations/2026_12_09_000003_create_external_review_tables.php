<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('approval_stages', function (Blueprint $table): void {
            $table->uuid('id')->primary();
            $table->foreignUuid('workspace_id')->constrained()->cascadeOnDelete();
            $table->foreignUuid('post_id')->constrained()->cascadeOnDelete();
            $table->unsignedTinyInteger('stage_order')->default(1);
            $table->string('label', 120);
            $table->string('approver_type', 32)->default('external_guest'); // internal_user | external_guest
            $table->string('approver_email')->nullable();
            $table->string('status', 32)->default('pending'); // pending | approved | changes_requested
            $table->string('approved_content_hash', 64)->nullable();
            $table->unsignedInteger('approved_revision')->nullable();
            $table->text('feedback')->nullable();
            $table->timestamp('decided_at')->nullable();
            $table->timestamps();

            $table->index(['workspace_id', 'post_id', 'stage_order']);
        });

        Schema::create('review_tokens', function (Blueprint $table): void {
            $table->uuid('id')->primary();
            $table->foreignUuid('workspace_id')->constrained()->cascadeOnDelete();
            $table->foreignUuid('post_id')->constrained()->cascadeOnDelete();
            $table->foreignUuid('approval_stage_id')->nullable()->constrained('approval_stages')->nullOnDelete();
            $table->foreignUuid('created_by')->nullable()->constrained('users')->nullOnDelete();
            $table->string('token_hash', 64)->unique();
            $table->string('reviewer_name', 120)->nullable();
            $table->string('reviewer_email')->nullable();
            $table->unsignedInteger('bound_revision');
            $table->string('bound_content_hash', 64);
            $table->timestamp('expires_at');
            $table->timestamp('used_at')->nullable();
            $table->timestamp('revoked_at')->nullable();
            $table->timestamps();

            $table->index(['workspace_id', 'post_id']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('review_tokens');
        Schema::dropIfExists('approval_stages');
    }
};
