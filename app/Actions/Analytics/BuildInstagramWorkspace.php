<?php

declare(strict_types=1);

namespace App\Actions\Analytics;

use App\Enums\Analytics\PublicationContentType;
use App\Enums\SocialAccount\Platform;
use App\Models\AnalyticsAccountDailySnapshot;
use App\Models\AnalyticsPublication;
use App\Models\SocialAccount;
use App\Models\Workspace;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Str;

class BuildInstagramWorkspace
{
    /** @return array<string, mixed>|null */
    public function execute(Workspace $workspace, ?string $selectedChannel): ?array
    {
        $channels = $workspace->socialAccounts()->connected()
            ->whereIn('platform', [Platform::Instagram, Platform::InstagramFacebook])
            ->orderBy('username')->orderBy('id')->get();
        $channel = $selectedChannel === null ? $channels->first() : $channels->firstWhere('id', $selectedChannel);
        abort_if($selectedChannel !== null && $channel === null, 404);
        if ($channel === null) {
            return null;
        }

        $channel->load('analyticsSyncStates');
        $now = now();
        $publications = AnalyticsPublication::query()->whereBelongsTo($workspace)->whereBelongsTo($channel)
            ->available()->where('provider_published_at', '<=', $now)
            ->with(['dailySnapshots' => fn (HasMany $snapshots): HasMany => $snapshots->latest('date')->limit(1)])
            ->latest('provider_published_at')->latest('id');
        $feed = (clone $publications)->where('content_type', '!=', PublicationContentType::Story);
        $stories = (clone $publications)->where('content_type', PublicationContentType::Story);
        $recent = (clone $feed)->limit(300)->get()->map(fn (AnalyticsPublication $post): array => $this->item($post));
        $measured = $recent->whereNotNull('views');
        $reference = $measured->where('views', '>', 0)->sortByDesc('views')->first();
        $candidates = collect([
            'Most viewed' => $reference,
            'Latest feed post' => $recent->first(),
            'Most saves per view' => $measured->where('views', '>', 0)->where('saves', '>', 0)
                ->sortByDesc(fn ($post) => $post['saves'] / $post['views'])->first(),
            'Most liked' => $recent->where('likes', '>', 0)->sortByDesc('likes')->first(),
            'Earlier post' => $recent->take(8)->last(),
        ])->filter()->unique('id')->take(3)->map(fn ($item, $reason) => [
            'reason' => $reason,
            'source' => $item,
            'format_count' => $measured->where('format', $item['format'])->count(),
            'median_views' => $measured->where('format', $item['format'])->median('views'),
        ])->values()->all();
        $followers = AnalyticsAccountDailySnapshot::query()->whereBelongsTo($workspace)->whereBelongsTo($channel)
            ->whereNotNull('followers_count')->latest('date')->first();

        return [
            'channels' => $channels->map(fn (SocialAccount $account): array => [
                'id' => $account->id, 'label' => $account->handle_label,
            ])->all(),
            'id' => $channel->id,
            'label' => $channel->handle_label,
            'sync' => app(RefreshInstagramHistory::class)->status($channel),
            'followers' => $followers?->followers_count,
            'followers_date' => $followers?->date->toDateString(),
            'feed_count' => (clone $feed)->count(),
            'story_count' => (clone $stories)->count(),
            'active_count' => (clone $stories)->where('provider_published_at', '>', $now->copy()->subDay())->count(),
            'feed' => $recent->take(8)->values()->all(),
            'stories' => $stories->limit(8)->get()->map(fn (AnalyticsPublication $story): array => [
                ...$this->item($story),
                'expires_at' => $story->provider_published_at->addDay()->toIso8601String(),
            ])->all(),
            'options' => $candidates,
            'experiment' => $reference === null ? null : [
                'source' => $reference,
                'measured_count' => $measured->count(),
                'format_count' => $measured->where('format', $reference['format'])->count(),
                'median_views' => $measured->where('format', $reference['format'])->median('views'),
            ],
        ];
    }

    /** @return array<string, mixed> */
    private function item(AnalyticsPublication $publication): array
    {
        $snapshot = $publication->dailySnapshots->first();
        $link = $publication->permalink;
        $host = is_string($link) ? strtolower((string) parse_url($link, PHP_URL_HOST)) : '';
        $instagramLink = parse_url((string) $link, PHP_URL_SCHEME) === 'https'
            && ($host === 'instagram.com' || Str::endsWith($host, '.instagram.com'));

        return [
            'id' => $publication->id,
            'format' => $publication->content_type->value,
            'caption' => Str::limit(strip_tags((string) $publication->excerpt), 180),
            'published_at' => $publication->provider_published_at->toIso8601String(),
            'observed_at' => ($snapshot?->provider_observed_at ?? $snapshot?->collected_at)?->toIso8601String(),
            'url' => $instagramLink ? $link : null,
            'views' => $snapshot?->views_count,
            'likes' => $snapshot?->reactions_count,
            'saves' => $snapshot?->saves_count,
        ];
    }
}
