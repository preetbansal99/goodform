<?php

declare(strict_types=1);

namespace App\Actions\Goodform;

use App\Models\CompetitorAccount;
use App\Models\Workspace;
use Illuminate\Support\Str;

final class WorkspaceTrendMatches
{
    /** Match locally so handles and workspace terms never become public search queries. */
    public static function find(Workspace $workspace, array $items): array
    {
        $brand = BrandProfile::read($workspace);
        $brandKeywords = collect(preg_split('/[^a-z0-9_]+/i', Str::lower((string) ($brand['markdown'] ?? ''))) ?: [])
            ->filter(fn (string $word): bool => strlen($word) >= 4)
            ->reject(fn (string $word): bool => in_array($word, ['with', 'that', 'this', 'from', 'your', 'about', 'brand', 'voice', 'audience', 'content'], true))
            ->take(20);

        $terms = CompetitorAccount::query()->whereBelongsTo($workspace)->pluck('handle')
            ->merge($workspace->socialAccounts()->connected()->pluck('username'))
            ->merge($brandKeywords)
            ->filter()->map(fn ($term) => Str::lower(ltrim(trim((string) $term), '@')))
            ->filter(fn ($term) => $term !== '')->unique()->values();

        if ($terms->isEmpty()) {
            return [];
        }

        return collect($items)->filter(function ($item) use ($terms) {
            $haystack = Str::lower(trim(($item['title'] ?? '').' '.($item['category'] ?? '')));

            return $terms->contains(fn ($term) => preg_match('/(?<![\pL\pN_])'.preg_quote($term, '/').'(?![\pL\pN_])/u', $haystack) === 1);
        })->take(8)->values()->all();
    }
}
