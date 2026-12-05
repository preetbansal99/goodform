<?php

declare(strict_types=1);

namespace App\Actions\Goodform;

use App\Actions\Analytics\BuildGoodformLearning;
use App\Enums\Analytics\PublicationContentType;
use App\Enums\BrainFormat;
use App\Models\AnalyticsPublication;
use App\Models\AnalyticsPublicationDailySnapshot;
use App\Models\GoodformBrainRun;
use App\Models\SocialAccount;
use App\Models\User;
use App\Models\Workspace;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Collection;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

class BuildBrainContext
{
    /**
     * @param  array<string, string>  $creator
     * @param  list<array<string, mixed>>  $publicTrends
     * @return array<string, mixed>
     */
    public static function execute(
        Workspace $workspace,
        User $author,
        BrainFormat $format,
        array $creator,
        string $brief,
        ?SocialAccount $channel,
        array $publicTrends,
        ?AnalyticsPublication $source = null,
    ): array {
        $contentType = $channel === null ? null : $format->analyticsType($channel->platform);
        [$evidence, $scope] = self::collectEvidence($channel, $contentType, $source);

        $memory = [];
        if ($channel !== null && $contentType !== null) {
            $memory = app(BuildGoodformLearning::class)->memory($workspace->id, $channel->id, $contentType);
        }

        $channelContext = BuildInstagramAudience::brainEvidence($workspace, $channel);
        $references = array_map(static fn (array $entry): array => [
            'id' => $entry['id'], 'kind' => 'brand_reference', 'title' => $entry['label'],
            'reference_type' => $entry['kind'], 'excerpt' => $entry['note'], 'platform' => 'instagram',
        ], $channelContext['references']);

        return [
            'version' => 'strategy-v4',
            'format' => $format->value,
            'creator' => $creator,
            'production_brief' => $brief,
            'channel_id' => $channel?->id,
            'scope' => $scope,
            'selected_post_id' => $source === null ? null : 'post:'.$source->id,
            'evidence' => [...$evidence, ...$references, ...array_slice($publicTrends, 0, 20)],
            'creator_memory' => $memory,
            'audience' => $channelContext['audience'],
            'creator_feedback' => self::recentFeedback($workspace, $author, $format, $creator),
            'as_of' => now()->toIso8601String(),
        ];
    }

    /** @return array{list<array<string, mixed>>, string} */
    public static function collectEvidence(?SocialAccount $channel, ?PublicationContentType $contentType = null, ?AnalyticsPublication $source = null): array
    {
        if ($channel === null) {
            return [[], 'No connected-account history selected.'];
        }

        $query = AnalyticsPublication::query()
            ->where('workspace_id', $channel->workspace_id)
            ->whereBelongsTo($channel)
            ->available()
            ->whereNotNull('provider_published_at')
            ->with(['dailySnapshots' => fn (HasMany $snapshots): HasMany => $snapshots->latest('date')->limit(1)])
            ->latest('provider_published_at');

        $available = collect();
        $scope = 'Recent posts from the selected channel across formats.';
        if ($contentType !== null) {
            $available = (clone $query)->where('content_type', $contentType)->limit(8)->get();
            if ($available->isNotEmpty()) {
                $scope = 'Recent posts from the selected channel and comparable format.';
            }
        }

        if ($available->isEmpty()) {
            $available = $query->limit(8)->get();
        }
        if ($source !== null) {
            $available = $available->prepend($source)->unique('id')->take(8);
            $scope = 'Your selected post and available comparisons from the same channel.';
        }
        if ($available->isEmpty()) {
            return [[], 'No published history is available for the selected channel.'];
        }

        return [self::publicationEvidence($available->values()), $scope];
    }

    public static function source(?SocialAccount $channel, string $id): AnalyticsPublication
    {
        $source = $channel === null ? null : AnalyticsPublication::query()
            ->where('workspace_id', $channel->workspace_id)->whereBelongsTo($channel)
            ->available()->whereNotNull('provider_published_at')
            ->with(['dailySnapshots' => fn (HasMany $snapshots): HasMany => $snapshots->latest('date')->limit(1)])
            ->find($id);

        if ($source === null) {
            throw ValidationException::withMessages(['source_id' => 'Choose an available post from this channel.']);
        }

        return $source;
    }

    public static function imagePreview(?AnalyticsPublication $source): ?string
    {
        if ($source?->platform->network() !== 'instagram') {
            return null;
        }

        $url = data_get($source->preview_metadata, 'thumbnail_url');
        if (! is_string($url) || strlen($url) > 8192 || ! filter_var($url, FILTER_VALIDATE_URL)) {
            return null;
        }

        $parts = parse_url($url);
        $host = strtolower($parts['host'] ?? '');
        if (($parts['scheme'] ?? '') !== 'https' || isset($parts['user']) || isset($parts['pass']) || isset($parts['port'])
            || ! Str::endsWith($host, ['.cdninstagram.com', '.fbcdn.net'])
            || ! preg_match('/\.(?:jpe?g|png|webp)$/i', $parts['path'] ?? '')) {
            return null;
        }

        return $url;
    }

    /**
     * @param  Collection<int, AnalyticsPublication>  $publications
     * @return list<array<string, mixed>>
     */
    private static function publicationEvidence(Collection $publications): array
    {
        return $publications->map(static function (AnalyticsPublication $publication): array {
            /** @var AnalyticsPublicationDailySnapshot|null $snapshot */
            $snapshot = $publication->dailySnapshots->first();
            $observed = $snapshot?->provider_observed_at ?? $snapshot?->collected_at ?? $publication->first_seen_at;

            return [
                'id' => 'post:'.$publication->id,
                'kind' => 'creator_result',
                'platform' => $publication->platform->value,
                'content_type' => $publication->content_type->value,
                'excerpt' => Str::limit(strip_tags($publication->excerpt ?? ''), 600),
                'published_at' => $publication->provider_published_at?->toIso8601String(),
                'observed_at' => $observed?->toIso8601String(),
                'metrics' => collect($snapshot?->metrics ?? [])
                    ->only(['views', 'reactions', 'comments', 'shares', 'saves', 'average_watch_time_milliseconds'])
                    ->filter(fn (array $metric): bool => data_get($metric, 'availability') === 'available')
                    ->all(),
            ];
        })->all();
    }

    /**
     * @param  array<string, string>  $creator
     * @return list<array<string, mixed>>
     */
    private static function recentFeedback(Workspace $workspace, User $author, BrainFormat $format, array $creator): array
    {
        return GoodformBrainRun::query()->forAuthor($workspace, $author)
            ->where('format', $format->value)
            ->whereNotNull('feedback')
            ->latest()
            ->limit(20)
            ->get()
            ->filter(fn (GoodformBrainRun $run): bool => $run->context()['creator'] === $creator)
            ->flatMap(fn (GoodformBrainRun $run): Collection => collect($run->feedback)
                ->reverse()
                ->unique('candidate_id')
                ->filter(fn (array $review): bool => $review['reuse'])
                ->map(fn (array $review): array => [
                    'candidate_title' => $review['candidate_title'],
                    'scores' => $review['scores'],
                    'notes' => $review['notes'],
                    'decision' => $review['decision'],
                    'created_at' => $review['created_at'],
                ])
                ->values())
            ->sortByDesc('created_at')
            ->take(6)
            ->values()
            ->all();
    }
}
