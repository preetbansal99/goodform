<?php

declare(strict_types=1);

namespace App\Models;

use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

class InboxConversation extends Model
{
    use HasUuids;

    protected $fillable = [
        'workspace_id',
        'social_account_id',
        'social_contact_id',
        'platform',
        'channel_type',
        'external_thread_id',
        'status',
        'last_inbound_at',
        'private_reply_sent',
        'ai_suggested_reply',
    ];

    protected function casts(): array
    {
        return [
            'last_inbound_at' => 'datetime',
            'private_reply_sent' => 'boolean',
        ];
    }

    public function workspace(): BelongsTo
    {
        return $this->belongsTo(Workspace::class);
    }

    public function contact(): BelongsTo
    {
        return $this->belongsTo(SocialContact::class, 'social_contact_id');
    }

    public function messages(): HasMany
    {
        return $this->hasMany(InboxMessage::class);
    }
}
