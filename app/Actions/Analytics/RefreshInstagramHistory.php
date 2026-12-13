<?php

declare(strict_types=1);

namespace App\Actions\Analytics;

use App\Enums\Analytics\SyncCollector;
use App\Enums\Analytics\SyncStatus;
use App\Enums\SocialAccount\GatedFeature;
use App\Jobs\Analytics\BootstrapAccountAnalytics;
use App\Jobs\Analytics\DiscoverAccountPublications;
use App\Models\AnalyticsSyncState;
use App\Models\SocialAccount;
use App\Support\ChannelPermissions;
use Illuminate\Support\Facades\Cache;
use Throwable;

class RefreshInstagramHistory
{
    /** Queue the existing collector. Its retries, provider limits and import rules also apply to requests from the workspace. */
    public function dispatch(SocialAccount $channel, bool $manual = false): void
    {
        if (! $channel->workspace->account->hasAppAccess()) {
            return;
        }

        $state = $this->activeState($channel);
        if (! ChannelPermissions::permits($channel, GatedFeature::PostHistory)) {
            if ($state) {
                app(AdvanceAnalyticsSyncState::class)->pause($state->id, $channel->id);
            }

            return;
        }

        if (! $this->isDue($state, $manual)) {
            return;
        }

        $key = $this->queueKey($channel, $state);
        if (! Cache::add($key, true, now()->addHours(2))) {
            return;
        }

        try {
            if ($state?->collector === SyncCollector::PublicationDiscovery) {
                DiscoverAccountPublications::dispatch($channel->id, $state->id);
            } else {
                BootstrapAccountAnalytics::dispatch($channel->id, true);
            }
        } catch (Throwable $exception) {
            Cache::forget($key);
            throw $exception;
        }
    }

    /** @return array{status: string, last_attempt_at: ?string, last_checked_at: ?string, story_error: ?string, error: ?string, queued: bool} */
    public function status(SocialAccount $channel): array
    {
        $state = $this->activeState($channel);
        $queued = Cache::has($this->queueKey($channel, $state));
        $attempted = $channel->analyticsSyncStates->filter(fn ($item): bool => filled(data_get($item->checkpoint, 'stories_attempted_at')))
            ->sortByDesc(fn ($item): ?string => data_get($item->checkpoint, 'stories_attempted_at'))->first();
        $checkedAt = $channel->analyticsSyncStates->map(fn ($item): ?string => data_get($item->checkpoint, 'stories_checked_at'))->max();
        $storyResult = data_get($attempted?->checkpoint, 'story_check');

        return [
            'status' => $this->statusLabel($channel, $state, $queued),
            'last_attempt_at' => data_get($attempted?->checkpoint, 'stories_attempted_at'),
            'last_checked_at' => $checkedAt,
            'story_error' => $storyResult === 'complete' ? null : $storyResult,
            'error' => $state?->last_error_category,
            'queued' => $queued,
        ];
    }

    private function statusLabel(SocialAccount $channel, ?AnalyticsSyncState $state, bool $queued): string
    {
        if (! ChannelPermissions::permits($channel, GatedFeature::PostHistory)) {
            return 'permission';
        }
        if ($queued) {
            return 'queued';
        }
        if ($state?->status === SyncStatus::Failed) {
            return 'failed';
        }
        if ($state?->status === SyncStatus::Running && filled($state->last_error_category)) {
            return 'waiting';
        }
        if ($this->isDue($state, false)) {
            return 'due';
        }
        if ($state && ! $state->isTerminal()) {
            return 'running';
        }

        return 'fresh';
    }

    private function activeState(SocialAccount $channel): ?AnalyticsSyncState
    {
        $backfill = $channel->analyticsSyncStates->firstWhere('collector', SyncCollector::PublicationBackfill);
        if (! $backfill || ! $backfill->isTerminal() || $backfill->status === SyncStatus::Failed) {
            return $backfill;
        }

        return $channel->analyticsSyncStates->firstWhere('collector', SyncCollector::PublicationDiscovery);
    }

    private function isDue(?AnalyticsSyncState $state, bool $manual): bool
    {
        if (! $state || $state->status === SyncStatus::Paused) {
            return true;
        }

        if ($state->status === SyncStatus::Running) {
            return blank($state->last_error_category) && $state->updated_at->lt(now()->subHours(2));
        }

        if ($state->collector === SyncCollector::PublicationBackfill) {
            if ($state->status === SyncStatus::Failed) {
                return $state->last_error_category === 'queue_failed' || $manual;
            }

            return $state->updated_at->lt(now()->subHours(2));
        }

        $reference = $state->last_success_at;
        if ($state->status === SyncStatus::Failed) {
            $reference = $state->updated_at;
        }
        if ($reference === null) {
            return true;
        }
        if ($manual) {
            return $reference->lte(now()->subMinute());
        }

        $hours = max(1, min(24, (int) config('trypost.analytics.discovery_interval_hours')));

        $now = now('UTC');
        $latestScheduledAt = $now->startOfHour()->subHours($now->hour % $hours);

        return $reference->lt($latestScheduledAt) && $reference->lte(now()->subMinute());
    }

    /** A changed checkpoint acknowledges a queued request, even when a page completed in the same second. */
    private function queueKey(SocialAccount $channel, ?AnalyticsSyncState $state): string
    {
        $revision = data_get($state?->checkpoint, 'revision', 0);

        return "goodform:instagram-history:{$channel->id}:{$state?->id}:{$state?->status->value}:{$revision}";
    }
}
