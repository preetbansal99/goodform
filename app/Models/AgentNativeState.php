<?php

declare(strict_types=1);

namespace App\Models;

use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class AgentNativeState extends Model
{
    use HasUuids;

    protected $fillable = [
        'workspace_id',
        'user_id',
        'key',
        'value',
        'version',
        'updated_by_surface',
    ];

    protected function casts(): array
    {
        return [
            'value' => 'array',
            'version' => 'integer',
        ];
    }

    public function workspace(): BelongsTo
    {
        return $this->belongsTo(Workspace::class);
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }
}
