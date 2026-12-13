<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('agent_runs', function (Blueprint $table): void {
            $table->uuid('id')->primary();
            $table->foreignUuid('workspace_id')->constrained()->cascadeOnDelete();
            $table->foreignUuid('user_id')->constrained()->cascadeOnDelete();
            $table->string('agent_type', 64);
            $table->string('status', 32);
            $table->text('goal');
            $table->json('input')->nullable();
            $table->json('result')->nullable();
            $table->text('error_message')->nullable();

            $table->string('provider', 64)->nullable();
            $table->string('model', 128)->nullable();
            $table->char('brand_profile_hash', 64)->nullable();
            $table->char('brief_hash', 64)->nullable();
            $table->char('configuration_hash', 64)->nullable();

            $table->unsignedInteger('current_step')->default(0);
            $table->unsignedInteger('max_steps')->default(8);
            $table->unsignedBigInteger('prompt_tokens')->default(0);
            $table->unsignedBigInteger('completion_tokens')->default(0);
            $table->unsignedBigInteger('token_budget')->default(32000);
            $table->unsignedBigInteger('cost_micros')->default(0);
            $table->unsignedBigInteger('cost_budget_micros')->default(500000);

            $table->uuid('correlation_id')->nullable();
            $table->uuid('causation_id')->nullable();
            $table->unsignedSmallInteger('hop_depth')->default(0);
            $table->string('idempotency_key', 128)->nullable();

            $table->timestamp('last_heartbeat_at')->nullable();
            $table->timestamp('started_at')->nullable();
            $table->timestamp('completed_at')->nullable();
            $table->timestamp('cancelled_at')->nullable();
            $table->timestamps();

            $table->index(['workspace_id', 'status', 'created_at']);
            $table->index(['status', 'last_heartbeat_at']);
            $table->unique(['workspace_id', 'idempotency_key']);
        });

        Schema::create('agent_steps', function (Blueprint $table): void {
            $table->uuid('id')->primary();
            $table->foreignUuid('agent_run_id')->constrained('agent_runs')->cascadeOnDelete();
            $table->unsignedInteger('step_number');
            $table->string('kind', 32);
            $table->string('status', 32);
            $table->string('tool_name', 128)->nullable();
            $table->string('tool_call_id', 128)->nullable();
            $table->json('input')->nullable();
            $table->json('output')->nullable();
            $table->text('error_message')->nullable();

            $table->unsignedInteger('prompt_tokens')->default(0);
            $table->unsignedInteger('completion_tokens')->default(0);
            $table->unsignedInteger('cost_micros')->default(0);
            $table->unsignedInteger('duration_ms')->nullable();

            $table->string('consent_status', 24)->nullable();
            $table->foreignUuid('consented_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamp('consented_at')->nullable();

            $table->timestamp('started_at')->nullable();
            $table->timestamp('completed_at')->nullable();
            $table->timestamps();

            $table->unique(['agent_run_id', 'step_number']);
            $table->index(['agent_run_id', 'status']);
        });

        Schema::create('agent_run_events', function (Blueprint $table): void {
            $table->uuid('id')->primary();
            $table->foreignUuid('agent_run_id')->constrained('agent_runs')->cascadeOnDelete();
            $table->unsignedBigInteger('seq');
            $table->string('event_type', 48);
            $table->json('payload');
            $table->timestamp('created_at')->useCurrent();

            $table->unique(['agent_run_id', 'seq']);
            $table->index(['agent_run_id', 'event_type']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('agent_run_events');
        Schema::dropIfExists('agent_steps');
        Schema::dropIfExists('agent_runs');
    }
};
