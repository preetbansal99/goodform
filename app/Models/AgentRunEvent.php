<?php

declare(strict_types=1);

namespace App\Models;

use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Str;

class AgentRunEvent extends Model
{
    use HasUuids;

    public const int MAX_BROADCAST_SUMMARY_CHARS = 512;

    public $timestamps = false;

    protected $fillable = [
        'agent_run_id',
        'seq',
        'event_type',
        'payload',
        'created_at',
    ];

    protected function casts(): array
    {
        return [
            'seq' => 'integer',
            'payload' => 'array',
            'created_at' => 'immutable_datetime',
        ];
    }

    public function run(): BelongsTo
    {
        return $this->belongsTo(AgentRun::class, 'agent_run_id');
    }

    /**
     * Claim-Check compact broadcast envelope guaranteed to stay well under 2 KB.
     *
     * @return array{id: string, agent_run_id: string, seq: int, event_type: string, summary: string|null, status: string|null, step_number: int|null, created_at: string|null}
     */
    public function toCompactEnvelope(): array
    {
        $rawSummary = $this->payload['summary'] ?? $this->payload['message'] ?? null;

        return [
            'id' => $this->id,
            'agent_run_id' => $this->agent_run_id,
            'seq' => $this->seq,
            'event_type' => $this->event_type,
            'summary' => is_string($rawSummary) ? Str::limit($rawSummary, self::MAX_BROADCAST_SUMMARY_CHARS) : null,
            'status' => isset($this->payload['status']) && is_string($this->payload['status']) ? $this->payload['status'] : null,
            'step_number' => isset($this->payload['step_number']) ? (int) $this->payload['step_number'] : null,
            'created_at' => $this->created_at?->toIso8601String(),
        ];
    }
}
