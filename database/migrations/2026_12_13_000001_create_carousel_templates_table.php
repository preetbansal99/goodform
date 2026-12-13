<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('carousel_templates', function (Blueprint $table): void {
            $table->uuid('id')->primary();
            $table->foreignUuid('workspace_id')->constrained('workspaces')->cascadeOnDelete();
            $table->foreignUuid('user_id')->nullable()->constrained('users')->nullOnDelete();
            $table->string('name', 120);
            $table->string('aspect_ratio', 8)->default('9:16');
            $table->string('layout_style', 32)->default('classic');
            $table->string('bg_color', 16)->default('#0F172A');
            $table->string('fg_color', 16)->default('#F8FAFC');
            $table->string('accent_color', 16)->default('#38BDF8');
            $table->string('font_family', 120)->default('Inter, system-ui, sans-serif');
            $table->string('background_image_path', 500)->nullable();
            $table->decimal('overlay_opacity', 3, 2)->default(0.35);
            $table->boolean('is_default')->default(false);
            $table->json('meta')->nullable();
            $table->timestamps();

            $table->index(['workspace_id', 'aspect_ratio']);
            $table->index(['workspace_id', 'created_at']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('carousel_templates');
    }
};
