<?php

declare(strict_types=1);

namespace App\Models;

use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class InboxMessage extends Model
{
    use HasUuids;

    protected $fillable = [
        'workspace_id',
        'inbox_conversation_id',
        'direction',
        'delivery_kind',
        'body',
        'human_approved',
        'approved_by',
        'sent_at',
    ];

    protected function casts(): array
    {
        return [
            'human_approved' => 'boolean',
            'sent_at' => 'datetime',
        ];
    }

    public function conversation(): BelongsTo
    {
        return $this->belongsTo(InboxConversation::class, 'inbox_conversation_id');
    }
}
