<?php

declare(strict_types=1);

namespace App\Models;

use App\Enums\Agent\AgentRunStatus;
use App\Events\AgentRunEventEmitted;
use App\Support\TraceSanitizer;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Facades\DB;

class AgentRun extends Model
{
    use HasUuids;

    protected $fillable = [
        'workspace_id',
        'user_id',
        'agent_type',
        'status',
        'goal',
        'input',
        'result',
        'error_message',
        'provider',
        'model',
        'brand_profile_hash',
        'brief_hash',
        'configuration_hash',
        'current_step',
        'max_steps',
        'prompt_tokens',
        'completion_tokens',
        'token_budget',
        'cost_micros',
        'cost_budget_micros',
        'correlation_id',
        'causation_id',
        'hop_depth',
        'idempotency_key',
        'last_heartbeat_at',
        'started_at',
        'completed_at',
        'cancelled_at',
    ];

    protected function casts(): array
    {
        return [
            'status' => AgentRunStatus::class,
            'input' => 'array',
            'result' => 'array',
            'current_step' => 'integer',
            'max_steps' => 'integer',
            'prompt_tokens' => 'integer',
            'completion_tokens' => 'integer',
            'token_budget' => 'integer',
            'cost_micros' => 'integer',
            'cost_budget_micros' => 'integer',
            'hop_depth' => 'integer',
            'last_heartbeat_at' => 'immutable_datetime',
            'started_at' => 'immutable_datetime',
            'completed_at' => 'immutable_datetime',
            'cancelled_at' => 'immutable_datetime',
        ];
    }

    public function workspace(): BelongsTo
    {
        return $this->belongsTo(Workspace::class);
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    public function steps(): HasMany
    {
        return $this->hasMany(AgentStep::class)->orderBy('step_number');
    }

    public function events(): HasMany
    {
        return $this->hasMany(AgentRunEvent::class)->orderBy('seq');
    }

    public function isTerminal(): bool
    {
        return $this->status->isTerminal();
    }

    public function totalTokens(): int
    {
        return (int) $this->prompt_tokens + (int) $this->completion_tokens;
    }

    public function remainingTokens(): int
    {
        return max(0, (int) $this->token_budget - $this->totalTokens());
    }

    public function remainingCostMicros(): int
    {
        return max(0, (int) $this->cost_budget_micros - (int) $this->cost_micros);
    }

    public function hasRemainingBudget(): bool
    {
        return $this->current_step < $this->max_steps
            && $this->totalTokens() < $this->token_budget
            && $this->cost_micros < $this->cost_budget_micros;
    }

    public function touchHeartbeat(): void
    {
        $this->forceFill(['last_heartbeat_at' => now()])->save();
    }

    /**
     * Atomically append a monotonically sequenced event for this run and broadcast
     * a compact (<2KB) Claim-Check envelope.
     *
     * @param  array<string, mixed>  $payload
     */
    public function appendEvent(string $eventType, array $payload = [], bool $broadcast = true): AgentRunEvent
    {
        $sanitizedPayload = TraceSanitizer::sanitizeArray($payload);

        $event = DB::transaction(function () use ($eventType, $sanitizedPayload): AgentRunEvent {
            self::query()->lockForUpdate()->findOrFail($this->id, ['id']);

            $nextSeq = ((int) $this->events()
                ->reorder('seq', 'desc')
                ->lockForUpdate()
                ->value('seq')) + 1;

            return AgentRunEvent::query()->create([
                'agent_run_id' => $this->id,
                'seq' => $nextSeq,
                'event_type' => $eventType,
                'payload' => $sanitizedPayload,
                'created_at' => now(),
            ]);
        });

        if ($broadcast) {
            event(new AgentRunEventEmitted($event));
        }

        return $event;
    }
}
