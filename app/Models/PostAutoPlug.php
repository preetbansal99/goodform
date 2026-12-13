<?php

declare(strict_types=1);

namespace App\Models;

use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class PostAutoPlug extends Model
{
    use HasUuids;

    protected $fillable = [
        'workspace_id',
        'post_id',
        'trigger_type',
        'delay_minutes',
        'metric',
        'threshold',
        'body',
        'enabled',
        'status',
        'triggered_at',
        'published_reply_id',
    ];

    protected function casts(): array
    {
        return [
            'delay_minutes' => 'integer',
            'threshold' => 'integer',
            'enabled' => 'boolean',
            'triggered_at' => 'datetime',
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
