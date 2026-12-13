<?php

declare(strict_types=1);

namespace App\Models;

use App\Enums\BrainFormat;
use App\Enums\BrainRunStatus;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;

class GoodformBrainRun extends Model
{
    use HasUuids;

    public const int EXPIRY_MINUTES = 15;

    protected $fillable = [
        'workspace_id',
        'user_id',
        'format',
        'provider',
        'model',
        'configuration_hash',
        'brief_hash',
        'brief',
        'status',
        'consented_at',
        'result',
        'feedback',
        'draft_ids',
    ];

    protected $hidden = ['brief', 'configuration_hash', 'result', 'feedback'];

    protected function casts(): array
    {
        return [
            'format' => BrainFormat::class,
            'status' => BrainRunStatus::class,
            'brief' => 'encrypted',
            'consented_at' => 'immutable_datetime',
            'result' => 'encrypted:array',
            'feedback' => 'encrypted:array',
            'draft_ids' => 'array',
        ];
    }

    public function scopeForAuthor(Builder $query, Workspace $workspace, User $author): Builder
    {
        return $query->where('workspace_id', $workspace->id)->where('user_id', $author->id);
    }

    /** @return array<string, mixed> */
    public function context(): array
    {
        return json_decode($this->brief, true, 512, JSON_THROW_ON_ERROR);
    }

    public function isExpired(): bool
    {
        return $this->created_at->copy()->addMinutes(self::EXPIRY_MINUTES)->isPast();
    }

    public function hasOutdatedBrandProfile(Workspace $workspace): bool
    {
        $markdown = $this->context()['brand_profile'] ?? null;

        return $markdown !== null && $markdown !== $workspace->goodform_brand_profile;
    }
}
