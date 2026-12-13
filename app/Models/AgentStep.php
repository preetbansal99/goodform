<?php

declare(strict_types=1);

namespace App\Models;

use App\Enums\Agent\AgentStepKind;
use App\Enums\Agent\AgentStepStatus;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class AgentStep extends Model
{
    use HasUuids;

    public const string CHATGPT_IDEA_TOOL = 'chatgpt-idea-generation';

    protected $fillable = [
        'agent_run_id',
        'step_number',
        'kind',
        'status',
        'tool_name',
        'tool_call_id',
        'input',
        'output',
        'error_message',
        'prompt_tokens',
        'completion_tokens',
        'cost_micros',
        'duration_ms',
        'consent_status',
        'consented_by',
        'consented_at',
        'started_at',
        'completed_at',
    ];

    protected function casts(): array
    {
        return [
            'kind' => AgentStepKind::class,
            'status' => AgentStepStatus::class,
            'step_number' => 'integer',
            'input' => 'array',
            'output' => 'array',
            'prompt_tokens' => 'integer',
            'completion_tokens' => 'integer',
            'cost_micros' => 'integer',
            'duration_ms' => 'integer',
            'consented_at' => 'immutable_datetime',
            'started_at' => 'immutable_datetime',
            'completed_at' => 'immutable_datetime',
        ];
    }

    public function run(): BelongsTo
    {
        return $this->belongsTo(AgentRun::class, 'agent_run_id');
    }

    public function consentedBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'consented_by');
    }
}
