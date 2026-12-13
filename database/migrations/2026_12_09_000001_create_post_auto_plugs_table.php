<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('post_auto_plugs', function (Blueprint $table): void {
            $table->uuid('id')->primary();
            $table->foreignUuid('workspace_id')->constrained()->cascadeOnDelete();
            $table->foreignUuid('post_id')->constrained()->cascadeOnDelete();
            $table->string('trigger_type', 32)->default('delay'); // delay | milestone
            $table->unsignedInteger('delay_minutes')->nullable();
            $table->string('metric', 32)->nullable(); // likes | replies | reposts | views
            $table->unsignedInteger('threshold')->nullable();
            $table->text('body');
            $table->boolean('enabled')->default(true);
            $table->string('status', 32)->default('pending'); // pending | triggered | cancelled
            $table->timestamp('triggered_at')->nullable();
            $table->string('published_reply_id')->nullable();
            $table->timestamps();

            $table->index(['workspace_id', 'post_id']);
            $table->index(['status', 'enabled']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('post_auto_plugs');
    }
};
