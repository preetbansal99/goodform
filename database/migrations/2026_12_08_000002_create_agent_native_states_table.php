<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('agent_native_states', function (Blueprint $table): void {
            $table->uuid('id')->primary();
            $table->foreignUuid('workspace_id')->constrained()->cascadeOnDelete();
            $table->foreignUuid('user_id')->constrained()->cascadeOnDelete();
            $table->string('key', 64);
            $table->json('value');
            $table->unsignedInteger('version')->default(1);
            $table->string('updated_by_surface', 16)->default('ui');
            $table->timestamps();

            $table->unique(['workspace_id', 'user_id', 'key']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('agent_native_states');
    }
};
