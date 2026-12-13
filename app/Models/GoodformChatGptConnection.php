<?php

declare(strict_types=1);

namespace App\Models;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;

class GoodformChatGptConnection extends Model
{
    use HasUuids;

    protected $table = 'goodform_chatgpt_connections';

    protected $fillable = ['workspace_id', 'user_id', 'registration'];

    protected $hidden = ['registration'];

    protected function casts(): array
    {
        return ['registration' => 'encrypted:array', 'permissions' => 'array'];
    }

    public function scopeForAuthor(Builder $query, string $workspaceId, string $userId): Builder
    {
        return $query->where('workspace_id', $workspaceId)->where('user_id', $userId);
    }

    public const PERMISSIONS = ['writing', 'ideas', 'brain', 'agent'];

    public function allows(string $feature): bool
    {
        return ($this->permissions[$feature] ?? false) === true;
    }

    public function canGenerate(): bool
    {
        $registration = $this->registration;

        return filled($registration['model'] ?? null)
            && in_array('chatgpt.tokens.use.direct', $registration['scopes'] ?? [], true)
            && (filled($registration['refresh_token'] ?? null) || (
                filled($registration['access_token'] ?? null) && $registration['expires_at'] > now()->timestamp
            ));
    }
}
