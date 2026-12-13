<?php

declare(strict_types=1);

namespace App\Models;

use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class DmAutomationRule extends Model
{
    use HasUuids;

    protected $fillable = [
        'workspace_id',
        'name',
        'platform',
        'trigger_event',
        'keywords',
        'reply_template',
        'hourly_cap',
        'require_human_approval',
        'active',
    ];

    protected function casts(): array
    {
        return [
            'keywords' => 'array',
            'hourly_cap' => 'integer',
            'require_human_approval' => 'boolean',
            'active' => 'boolean',
        ];
    }

    public function workspace(): BelongsTo
    {
        return $this->belongsTo(Workspace::class);
    }
}
