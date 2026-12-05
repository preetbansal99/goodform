<?php

declare(strict_types=1);

namespace App\Actions\Goodform;

use App\Actions\Analytics\ResolveAnalyticsAccountKey;
use App\Enums\Analytics\ObservationProvenance;
use App\Enums\SocialAccount\Platform;
use App\Models\AnalyticsAccountDailySnapshot;
use App\Models\GoodformInstagramReference;
use App\Models\SocialAccount;
use App\Models\Workspace;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Str;

final class BuildInstagramAudience
{
    public static function channels(Workspace $workspace): Builder
    {
        return SocialAccount::query()->whereBelongsTo($workspace)->connected()
            ->whereIn('platform', Platform::Instagram->networkPlatformValues());
    }

    public static function references(Workspace $workspace, SocialAccount $channel): Builder
    {
        return GoodformInstagramReference::query()->where('workspace_id', $workspace->id)
            ->where('social_account_id', $channel->id);
    }

    /** @return array<string, mixed> */
    public static function snapshot(SocialAccount $channel): array
    {
        $snapshot = $channel->goodform_audience_insights;
        if (data_get($snapshot, 'identity') !== $channel->platform_user_id) {
            return [];
        }

        unset($snapshot['identity']);

        return $snapshot;
    }

    /** @return array<string, mixed> */
    public static function summary(Workspace $workspace, SocialAccount $channel): array
    {
        $history = AnalyticsAccountDailySnapshot::query()->whereBelongsTo($workspace)
            ->where('social_account_key', app(ResolveAnalyticsAccountKey::class)->for($channel))->whereNotNull('followers_count')
            ->where('provenance', ObservationProvenance::Actual)->latest('date')->limit(2)->get();

        return [
            'snapshot' => self::snapshot($channel),
            'followers' => $history->map(fn (AnalyticsAccountDailySnapshot $day): array => [
                'date' => $day->date->toDateString(), 'count' => $day->followers_count,
            ])->values()->all(),
        ];
    }

    /** @return array{references: list<array<string, mixed>>, audience: ?array<string, mixed>} */
    public static function brainEvidence(Workspace $workspace, ?SocialAccount $channel): array
    {
        if ($channel === null || $channel->workspace_id !== $workspace->id || ! in_array($channel->platform->value, Platform::Instagram->networkPlatformValues(), true)
            || ! self::channels($workspace)->whereKey($channel->id)->exists()) {
            return ['references' => [], 'audience' => null];
        }

        $references = self::references($workspace, $channel)->latest('updated_at')->orderBy('id')->limit(12)
            ->get()->map(fn (GoodformInstagramReference $entry): array => [
                'id' => "reference:{$entry->id}", 'kind' => $entry->kind, 'label' => $entry->label,
                'note' => Str::limit($entry->note ?? '', 600), 'source' => 'workspace_member',
            ])->all();
        $summary = self::summary($workspace, $channel);
        $snapshot = data_get($summary, 'snapshot', []);
        $groups = collect(data_get($snapshot, 'groups', []))->filter(static fn (array $group): bool => data_get($group, 'status') === 'available'
            && CarbonImmutable::parse($group['observed_at'])->greaterThan(now()->subDays(7))
        )->all();
        $followers = data_get($summary, 'followers.0');

        return [
            'references' => $references,
            'audience' => $followers || $groups ? [
                'id' => "audience:{$channel->id}", 'kind' => 'aggregate_instagram_audience',
                'followers' => $followers, 'timeframe' => 'this_month', 'groups' => $groups,
            ] : null,
        ];
    }
}
