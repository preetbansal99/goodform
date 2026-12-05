<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('posts', function (Blueprint $table): void {
            $table->unsignedInteger('review_revision')->default(1);
            $table->unsignedInteger('approved_revision')->nullable();
            $table->string('approved_content_hash', 64)->nullable();
        });

        Schema::create('post_reviews', function (Blueprint $table): void {
            $table->id();
            $table->foreignUuid('post_id')->constrained()->cascadeOnDelete();
            $table->foreignUuid('reviewer_id')->nullable()->constrained('users')->nullOnDelete();
            $table->unsignedInteger('revision');
            $table->string('content_hash', 64);
            $table->string('decision');
            $table->json('checks')->nullable();
            $table->text('reason')->nullable();
            $table->timestamp('created_at');
        });

        // Legacy scheduling did not record which revision the human reviewed.
        DB::table('posts')->where('status', 'scheduled')->update([
            'status' => 'pending_approval',
            'approval_requested_at' => now(),
            'approved_by' => null,
            'approved_at' => null,
        ]);
    }

    public function down(): void
    {
        Schema::dropIfExists('post_reviews');

        Schema::table('posts', function (Blueprint $table): void {
            $table->dropColumn(['review_revision', 'approved_revision', 'approved_content_hash']);
        });
    }
};
