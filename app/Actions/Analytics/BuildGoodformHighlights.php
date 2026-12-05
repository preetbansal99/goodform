<?php

declare(strict_types=1);

namespace App\Actions\Analytics;

use App\Enums\SocialAccount\Platform;
use App\Models\AnalyticsPublication;
use App\Models\Workspace;
use Illuminate\Database\Eloquent\Relations\HasMany;

class BuildGoodformHighlights
{
    public function __construct(private readonly ScoreGoodformPosts $scoring) {}

    /** @return list<array<string, mixed>> */
    public function execute(Workspace $workspace): array
    {
        $publications = AnalyticsPublication::query()
            ->whereBelongsTo($workspace)
            ->available()
            ->whereIn('platform', Platform::analyticsValues())
            ->whereNotNull('provider_published_at')
            ->with(['dailySnapshots' => fn (HasMany $snapshots): HasMany => $snapshots
                ->latest('date')->limit(1)])
            ->latest('provider_published_at')
            ->limit(300)
            ->get();

        $posts = [];

        foreach ($publications as $publication) {
            $snapshot = $publication->dailySnapshots->first();
            $observedAt = $snapshot?->provider_observed_at ?? $snapshot?->collected_at;

            if ($snapshot === null || $observedAt === null || $observedAt->lessThan($publication->provider_published_at)
                || $snapshot->views_count === null || $snapshot->reactions_count === null
                || $snapshot->comments_count === null) {
                continue;
            }

            $posts[] = [
                'id' => $publication->id,
                'platform' => $publication->platform->value,
                'format' => $publication->content_type->value,
                'observation_hours' => (int) floor($publication->provider_published_at->diffInSeconds($observedAt) / 3600),
                'views' => $snapshot->views_count,
                'reactions' => $snapshot->reactions_count,
                'comments' => $snapshot->comments_count,
                'shares' => $snapshot->shares_count ?? 0,
                'excerpt' => $publication->excerpt,
            ];
        }

        return array_slice(array_values(array_filter(
            $this->scoring->execute($posts),
            fn (array $post): bool => $post['score'] !== null,
        )), 0, 5);
    }
}
