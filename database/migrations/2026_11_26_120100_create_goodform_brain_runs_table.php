<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('goodform_brain_runs', function (Blueprint $table): void {
            $table->uuid('id')->primary();
            $table->foreignUuid('workspace_id')->constrained()->cascadeOnDelete();
            $table->foreignUuid('user_id')->constrained()->cascadeOnDelete();
            $table->string('format', 24);
            $table->string('provider', 64);
            $table->string('model');
            $table->char('configuration_hash', 64);
            $table->char('brief_hash', 64);
            $table->longText('brief');
            $table->string('status', 16);
            $table->timestamp('consented_at')->nullable();
            $table->longText('result')->nullable();
            $table->longText('feedback')->nullable();
            $table->json('draft_ids')->nullable();
            $table->timestamps();

            $table->index(['workspace_id', 'user_id', 'created_at']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('goodform_brain_runs');
    }
};
