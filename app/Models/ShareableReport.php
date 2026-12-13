<?php

declare(strict_types=1);

namespace App\Models;

use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class ShareableReport extends Model
{
    use HasUuids;

    protected $fillable = [
        'workspace_id',
        'created_by',
        'title',
        'token_hash',
        'config',
        'white_label',
        'expires_at',
        'revoked_at',
        'view_count',
    ];

    protected function casts(): array
    {
        return [
            'config' => 'array',
            'white_label' => 'boolean',
            'expires_at' => 'datetime',
            'revoked_at' => 'datetime',
            'view_count' => 'integer',
        ];
    }

    public function isAccessible(): bool
    {
        if ($this->revoked_at !== null) {
            return false;
        }

        return $this->expires_at === null || $this->expires_at->isFuture();
    }

    public function workspace(): BelongsTo
    {
        return $this->belongsTo(Workspace::class);
    }
}
