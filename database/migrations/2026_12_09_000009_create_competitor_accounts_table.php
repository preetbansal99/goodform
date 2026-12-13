<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('competitor_accounts', function (Blueprint $table): void {
            $table->uuid('id')->primary();
            $table->foreignUuid('workspace_id')->constrained()->cascadeOnDelete();
            $table->string('platform', 32);
            $table->string('handle', 191);
            $table->string('display_name', 191)->nullable();
            $table->unsignedBigInteger('followers_count')->default(0);
            $table->decimal('engagement_rate', 6, 3)->default(0);
            $table->decimal('posts_per_week', 5, 2)->default(0);
            $table->json('top_formats')->nullable();
            $table->timestamp('last_synced_at')->nullable();
            $table->timestamps();

            $table->unique(['workspace_id', 'platform', 'handle']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('competitor_accounts');
    }
};
