<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('social_accounts', function (Blueprint $table): void {
            $table->json('goodform_audience_insights')->nullable();
        });

        Schema::create('goodform_instagram_references', function (Blueprint $table): void {
            $table->uuid('id')->primary();
            $table->foreignUuid('workspace_id')->constrained()->cascadeOnDelete();
            $table->foreignUuid('social_account_id')->constrained()->cascadeOnDelete();
            $table->string('kind', 20);
            $table->string('label', 100);
            $table->string('reference_key', 100);
            $table->text('note')->nullable();
            $table->timestamps();
            $table->unique(['social_account_id', 'kind', 'reference_key'], 'goodform_ig_reference_key');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('goodform_instagram_references');
        Schema::table('social_accounts', function (Blueprint $table): void {
            $table->dropColumn('goodform_audience_insights');
        });
    }
};
