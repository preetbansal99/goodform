<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('goodform_observations', function (Blueprint $table): void {
            $table->id();
            $table->foreignUuid('publication_id')->constrained('analytics_publications')->cascadeOnDelete();
            $table->unsignedSmallInteger('window_hours');
            $table->unsignedSmallInteger('distance_seconds');
            $table->timestamp('observed_at');
            $table->timestamp('recorded_at');
            $table->json('measurements');
            $table->unique(['publication_id', 'observed_at'], 'goodform_observation_instant');
        });

        Schema::create('goodform_experiments', function (Blueprint $table): void {
            $table->uuid('id')->primary();
            $table->foreignUuid('workspace_id')->constrained()->cascadeOnDelete();
            $table->foreignUuid('post_id')->constrained()->cascadeOnDelete();
            $table->foreignUuid('social_account_id')->constrained()->cascadeOnDelete();
            $table->unsignedInteger('review_revision');
            $table->string('content_hash', 64);
            $table->string('format');
            $table->string('title');
            $table->string('factor');
            $table->text('hypothesis');
            $table->string('metric');
            $table->unsignedSmallInteger('window_hours');
            $table->decimal('target_lift', 5, 2);
            $table->boolean('retrospective');
            $table->json('baseline');
            $table->timestamps();
            $table->unique(['post_id', 'review_revision']);
            $table->index(['workspace_id', 'social_account_id', 'format', 'created_at'], 'goodform_experiment_cohort');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('goodform_experiments');
        Schema::dropIfExists('goodform_observations');
    }
};
