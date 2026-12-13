<?php

declare(strict_types=1);

namespace App\Models;

use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class CompetitorAccount extends Model
{
    use HasUuids;

    protected $fillable = [
        'workspace_id',
        'platform',
        'handle',
        'display_name',
        'followers_count',
        'engagement_rate',
        'posts_per_week',
        'top_formats',
        'last_synced_at',
    ];

    protected function casts(): array
    {
        return [
            'followers_count' => 'integer',
            'engagement_rate' => 'float',
            'posts_per_week' => 'float',
            'top_formats' => 'array',
            'last_synced_at' => 'datetime',
        ];
    }

    public function workspace(): BelongsTo
    {
        return $this->belongsTo(Workspace::class);
    }
}
