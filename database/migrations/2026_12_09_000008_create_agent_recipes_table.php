<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('agent_recipes', function (Blueprint $table): void {
            $table->uuid('id')->primary();
            $table->foreignUuid('workspace_id')->constrained()->cascadeOnDelete();
            $table->foreignUuid('created_by')->nullable()->constrained('users')->nullOnDelete();
            $table->string('name', 140);
            $table->text('natural_language_prompt');
            $table->string('trigger_event', 64); // rss_new_item | trend_spike | post_milestone | schedule_weekly | manual
            $table->json('trigger_config')->nullable();
            $table->string('specialist', 48)->default('strategist'); // strategist | copywriter | reviewer | analyst
            $table->json('action_plan');
            $table->boolean('require_human_review')->default(true);
            $table->boolean('active')->default(true);
            $table->timestamp('last_triggered_at')->nullable();
            $table->timestamps();

            $table->index(['workspace_id', 'trigger_event', 'active']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('agent_recipes');
    }
};
