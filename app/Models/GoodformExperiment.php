<?php

declare(strict_types=1);

namespace App\Models;

use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class GoodformExperiment extends Model
{
    use HasUuids;

    public const array FACTORS = ['Result-first opening', 'Audience question', 'Practical tutorial', 'Trend response', 'Live challenge', 'Behind the scenes'];

    public const array METRICS = [
        'views' => 'Views',
        'engagement_rate' => 'Engagement rate',
        'retention' => 'Average percentage viewed',
    ];

    protected $fillable = [
        'workspace_id',
        'post_id',
        'social_account_id',
        'review_revision',
        'content_hash',
        'format',
        'title',
        'factor',
        'hypothesis',
        'metric',
        'window_hours',
        'target_lift',
        'retrospective',
        'baseline',
    ];

    protected $hidden = ['content_hash'];

    protected function casts(): array
    {
        return [
            'baseline' => 'array',
            'retrospective' => 'boolean',
            'review_revision' => 'integer',
            'target_lift' => 'float',
            'window_hours' => 'integer',
        ];
    }

    public function post(): BelongsTo
    {
        return $this->belongsTo(Post::class);
    }
}
