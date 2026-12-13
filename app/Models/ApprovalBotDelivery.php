<?php

declare(strict_types=1);

namespace App\Models;

use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class ApprovalBotDelivery extends Model
{
    use HasUuids;

    protected $fillable = [
        'workspace_id',
        'post_id',
        'channel',
        'opaque_approval_id',
        'bound_revision',
        'bound_content_hash',
        'status',
        'actor_handle',
        'expires_at',
        'decided_at',
    ];

    protected function casts(): array
    {
        return [
            'bound_revision' => 'integer',
            'expires_at' => 'datetime',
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
}
