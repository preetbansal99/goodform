<?php

declare(strict_types=1);

namespace App\Models;

use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;

class GoodformChat extends Model
{
    use HasUuids;

    protected $fillable = ['id', 'workspace_id', 'user_id', 'post_id', 'title', 'turns'];

    protected function casts(): array
    {
        return ['turns' => 'array'];
    }
}
