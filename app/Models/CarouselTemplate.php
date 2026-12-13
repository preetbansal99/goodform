<?php

declare(strict_types=1);

namespace App\Models;

use Illuminate\Database\Eloquent\Concerns\HasUuids;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class CarouselTemplate extends Model
{
    use HasUuids;

    protected $fillable = [
        'workspace_id',
        'user_id',
        'name',
        'aspect_ratio',
        'layout_style',
        'bg_color',
        'fg_color',
        'accent_color',
        'font_family',
        'background_image_path',
        'overlay_opacity',
        'is_default',
        'meta',
    ];

    protected function casts(): array
    {
        return [
            'overlay_opacity' => 'float',
            'is_default' => 'boolean',
            'meta' => 'array',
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

    public function imageUrl(): ?string
    {
        if (! is_string($this->background_image_path) || $this->background_image_path === '') {
            return null;
        }

        return '/workspace/tools/carousel-templates/'.$this->id.'/image';
    }

    /**
     * @return array<string, mixed>
     */
    public function toFrontendArray(): array
    {
        return [
            'id' => $this->id,
            'name' => $this->name,
            'aspect_ratio' => $this->aspect_ratio,
            'layout_style' => $this->layout_style,
            'bg_color' => $this->bg_color,
            'fg_color' => $this->fg_color,
            'accent_color' => $this->accent_color,
            'font_family' => $this->font_family,
            'overlay_opacity' => $this->overlay_opacity,
            'is_default' => $this->is_default,
            'image_url' => $this->imageUrl(),
            'is_preset' => false,
            'meta' => $this->meta ?? [],
        ];
    }
}
