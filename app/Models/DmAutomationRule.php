<?php

declare(strict_types=1);

namespace App\Models;

use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class DmAutomationRule extends Model
{
    use HasUuids;

    public const string APPROVAL_PER_DM = 'per_dm';

    public const string APPROVAL_RULE_APPROVED = 'rule_approved';

    protected $fillable = [
        'workspace_id',
        'name',
        'platform',
        'trigger_event',
        'keywords',
        'reply_template',
        'hourly_cap',
        'require_human_approval',
        'approval_mode',
        'approved_at',
        'approved_by_user_id',
        'active',
    ];

    protected function casts(): array
    {
        return [
            'keywords' => 'array',
            'hourly_cap' => 'integer',
            'require_human_approval' => 'boolean',
            'approved_at' => 'datetime',
            'active' => 'boolean',
        ];
    }

    public function workspace(): BelongsTo
    {
        return $this->belongsTo(Workspace::class);
    }

    public function isRuleApproved(): bool
    {
        return $this->approval_mode === self::APPROVAL_RULE_APPROVED
            && $this->approved_at !== null;
    }

    public function ruleDigest(): string
    {
        return hash('sha256', json_encode([
            'id' => $this->id,
            'platform' => $this->platform,
            'trigger_event' => $this->trigger_event,
            'keywords' => $this->keywords ?? [],
            'reply_template' => $this->reply_template,
            'hourly_cap' => (int) $this->hourly_cap,
        ], JSON_THROW_ON_ERROR));
    }
}
