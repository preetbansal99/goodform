<?php

declare(strict_types=1);

namespace App\Models;

use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

class ApprovalStage extends Model
{
    use HasUuids;

    protected $fillable = [
        'workspace_id',
        'post_id',
        'stage_order',
        'label',
        'approver_type',
        'approver_email',
        'status',
        'approved_content_hash',
        'approved_revision',
        'feedback',
        'decided_at',
    ];

    protected function casts(): array
    {
        return [
            'stage_order' => 'integer',
            'approved_revision' => 'integer',
            'decided_at' => 'datetime',
        ];
    }

    public function workspace(): BelongsTo
    {
        return $this->belongsTo(Workspace::class);
    }

    public function post(): BelongsTo
    {
        return $this->belongsTo(Post::class);
    }

    public function reviewTokens(): HasMany
    {
        return $this->hasMany(ReviewToken::class);
    }
}
