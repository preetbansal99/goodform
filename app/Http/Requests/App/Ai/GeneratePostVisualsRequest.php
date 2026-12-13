<?php

declare(strict_types=1);

namespace App\Http\Requests\App\Ai;

use App\Actions\Goodform\DesignVibeSkill;
use App\Enums\PostPlatform\ContentType;
use App\Enums\SocialAccount\Platform;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

class GeneratePostVisualsRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    /**
     * @return array<string, array<int, mixed>>
     */
    public function rules(): array
    {
        return [
            'prompt' => ['required_without:caption', 'nullable', 'string', 'min:3', 'max:2000'],
            'caption' => ['required_without:prompt', 'nullable', 'string', 'min:3', 'max:5000'],
            'vibe' => ['sometimes', 'nullable', 'string', Rule::in(DesignVibeSkill::VIBES)],
            'aspect_ratio' => ['sometimes', 'nullable', 'string', Rule::in(['1:1', '4:5', '9:16'])],
            'count' => ['sometimes', 'integer', 'min:1', 'max:4'],
            'platform' => ['nullable', Rule::enum(Platform::class)],
            'content_type' => ['nullable', Rule::enum(ContentType::class)],
            'chatgpt_consent' => ['sometimes', 'boolean'],
        ];
    }

    public function resolvedConcept(): string
    {
        $prompt = trim((string) $this->input('prompt', ''));
        $caption = trim((string) $this->input('caption', ''));

        if ($prompt !== '' && $caption !== '' && $prompt !== $caption) {
            return mb_substr("{$prompt} — {$caption}", 0, 260);
        }

        return $caption !== '' ? mb_substr($caption, 0, 260) : mb_substr($prompt, 0, 260);
    }

    public function resolvedVibe(): string
    {
        $explicit = $this->input('vibe');
        if (is_string($explicit) && $explicit !== '') {
            return $explicit;
        }

        $contentType = strtolower((string) $this->input('content_type', ''));
        if (str_contains($contentType, 'story') || str_contains($contentType, 'reel')) {
            return DesignVibeSkill::VIBE_FROSTED_STORY;
        }

        return DesignVibeSkill::VIBE_EDITORIAL;
    }

    public function resolvedAspectRatio(): string
    {
        $explicit = $this->input('aspect_ratio');
        if (is_string($explicit) && in_array($explicit, ['1:1', '4:5', '9:16'], true)) {
            return $explicit;
        }

        $contentType = strtolower((string) $this->input('content_type', ''));
        if (str_contains($contentType, 'story') || str_contains($contentType, 'reel')) {
            return '9:16';
        }

        $platform = strtolower((string) $this->input('platform', ''));
        if (str_contains($platform, 'instagram')) {
            return '4:5';
        }

        return '1:1';
    }

    public function resolvedCount(): int
    {
        return max(1, min(4, (int) ($this->input('count') ?? 3)));
    }
}
