<?php

declare(strict_types=1);

namespace App\Models;

use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class AgentRecipe extends Model
{
    use HasUuids;

    protected $fillable = [
        'workspace_id',
        'created_by',
        'name',
        'natural_language_prompt',
        'trigger_event',
        'trigger_config',
        'specialist',
        'action_plan',
        'require_human_review',
        'active',
        'last_triggered_at',
    ];

    protected function casts(): array
    {
        return [
            'trigger_config' => 'array',
            'action_plan' => 'array',
            'require_human_review' => 'boolean',
            'active' => 'boolean',
            'last_triggered_at' => 'datetime',
        ];
    }

    public function workspace(): BelongsTo
    {
        return $this->belongsTo(Workspace::class);
    }

    public function creator(): BelongsTo
    {
        return $this->belongsTo(User::class, 'created_by');
    }
}
