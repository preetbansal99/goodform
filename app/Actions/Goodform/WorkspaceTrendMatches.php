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
        $terms = CompetitorAccount::query()->whereBelongsTo($workspace)->pluck('handle')
            ->merge($workspace->socialAccounts()->connected()->pluck('username'))
            ->filter()->map(fn ($term) => Str::lower(ltrim(trim($term), '@')))
            ->filter(fn ($term) => $term !== '')->unique()->values();

        if ($terms->isEmpty()) {
            return [];
        }

        return collect($items)->filter(function ($item) use ($terms) {
            $title = Str::lower($item['title'] ?? '');

            return $terms->contains(fn ($term) => preg_match('/(?<![\pL\pN_])'.preg_quote($term, '/').'(?![\pL\pN_])/u', $title) === 1);
        })->take(8)->values()->all();
    }
}
