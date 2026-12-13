<?php

declare(strict_types=1);

namespace App\Actions\Goodform;

use App\Models\Workspace;
use Illuminate\Validation\ValidationException;

final class BrandProfile
{
    public const int MAX_BYTES = 24576;

    /**
     * @return array{markdown: string|null, hash: string|null, bytes: int, updated_at: string|null}
     */
    public static function read(Workspace $workspace): array
    {
        $markdown = $workspace->goodform_brand_profile;

        return [
            'markdown' => $markdown,
            'hash' => $markdown !== null ? hash('sha256', $markdown) : null,
            'bytes' => $markdown !== null ? strlen($markdown) : 0,
            'updated_at' => $workspace->updated_at?->toIso8601String(),
        ];
    }

    /**
     * Validate and store a workspace brand profile Markdown document.
     *
     * @return array{markdown: string|null, hash: string|null, bytes: int, updated_at: string|null}
     */
    public static function update(Workspace $workspace, string $markdown, string $field = 'brand_markdown'): array
    {
        if (strlen($markdown) > self::MAX_BYTES) {
            throw ValidationException::withMessages([$field => 'Use a Markdown profile of 24 KB or smaller.']);
        }

        if (str_starts_with($markdown, "\xEF\xBB\xBF")) {
            $markdown = substr($markdown, 3);
        }

        if (
            ! mb_check_encoding($markdown, 'UTF-8')
            || preg_match('/[\x00-\x08\x0B\x0C\x0E-\x1F\x7F]/', $markdown)
            || ! preg_match('/[^\s\p{Z}]/u', $markdown)
        ) {
            throw ValidationException::withMessages([$field => 'Enter non-empty UTF-8 Markdown.']);
        }

        $workspace->forceFill(['goodform_brand_profile' => $markdown])->save();

        return self::read($workspace->fresh());
    }

    /**
     * @return array{markdown: string|null, hash: string|null, bytes: int, updated_at: string|null}
     */
    public static function clear(Workspace $workspace): array
    {
        $workspace->forceFill(['goodform_brand_profile' => null])->save();

        return self::read($workspace->fresh());
    }
}
