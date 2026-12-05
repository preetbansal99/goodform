<?php

declare(strict_types=1);

use App\Enums\Analytics\SyncCollector;
use App\Enums\Analytics\SyncStatus;
use App\Enums\SocialAccount\Status;
use App\Jobs\Analytics\DiscoverAccountPublications;
use App\Models\AnalyticsSyncState;
use App\Models\SocialAccount;
use App\Models\User;
use App\Models\Workspace;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\Bus;

beforeEach(function () {
    $this->travelTo(CarbonImmutable::parse('2026-12-04 15:40:00 UTC'));
    Bus::fake();
    $this->owner = User::factory()->create();
    $this->workspace = Workspace::factory()->for($this->owner, 'owner')->create(['account_id' => $this->owner->account_id]);
    $this->owner->update(['current_workspace_id' => $this->workspace->id]);
    $this->actingAs($this->owner);
    $this->channel = SocialAccount::factory()->for($this->workspace)->instagram()->create();
    AnalyticsSyncState::factory()->create([
        ...AnalyticsSyncState::identityFor($this->channel), 'social_account_id' => $this->channel->id,
        'collector' => SyncCollector::PublicationBackfill, 'status' => SyncStatus::Complete,
    ]);
    $this->state = AnalyticsSyncState::factory()->create([
        ...AnalyticsSyncState::identityFor($this->channel), 'social_account_id' => $this->channel->id,
        'collector' => SyncCollector::PublicationDiscovery, 'status' => SyncStatus::Complete,
        'last_success_at' => now()->subHours(9),
    ]);
    $this->url = route('goodform.instagram.history.store', $this->channel->id);
});

test('opening a stale channel, refreshing again and waking its scheduler queue one discovery', function () {
    $this->getJson($this->url)->assertOk()->assertJsonPath('status', 'due');
    Bus::assertNotDispatched(DiscoverAccountPublications::class);
    $this->postJson($this->url)->assertOk()->assertJsonPath('queued', true);
    $this->postJson($this->url, ['manual' => true])->assertOk()->assertJsonPath('queued', true);
    $this->artisan('analytics:dispatch-publication-discovery', ['--platform' => ['instagram', 'instagram-facebook']])->assertSuccessful();

    Bus::assertDispatchedTimes(DiscoverAccountPublications::class, 1);
    Bus::assertDispatched(DiscoverAccountPublications::class, fn ($job): bool => $job->socialAccountId === $this->channel->id && $job->syncStateId === $this->state->id);
});

test('recent automatic and manual checks respect their cooldown and provider backoff', function () {
    $this->state->update(['last_success_at' => now()]);
    $this->postJson($this->url, ['manual' => true])->assertOk()->assertJsonPath('status', 'fresh');
    $this->state->update(['last_success_at' => now()->subMinutes(8)]);
    $this->postJson($this->url)->assertOk()->assertJsonPath('queued', false);
    $this->state->update(['status' => SyncStatus::Running, 'last_error_category' => 'rate_limited']);
    $this->postJson($this->url, ['manual' => true])->assertOk()->assertJsonPath('status', 'waiting');
    Bus::assertNotDispatched(DiscoverAccountPublications::class);
    $this->state->update(['status' => SyncStatus::Complete, 'last_error_category' => null]);
    $this->postJson($this->url, ['manual' => true])->assertOk()->assertJsonPath('queued', true);
    Bus::assertDispatchedTimes(DiscoverAccountPublications::class, 1);
});

test('another workspace, a different network and a disconnected channel cannot be refreshed or probed', function () {
    $other = SocialAccount::factory()->instagram()->create();
    $otherPlatform = SocialAccount::factory()->for($this->workspace)->x()->create();

    foreach ([$other, $otherPlatform] as $channel) {
        $url = route('goodform.instagram.history.store', $channel->id);
        $this->postJson($url)->assertNotFound();
        $this->getJson($url)->assertNotFound();
    }
    $this->channel->update(['status' => Status::Disconnected]);
    $this->postJson($this->url)->assertNotFound();
    Bus::assertNotDispatched(DiscoverAccountPublications::class);
});

test('the next three-hour slot runs even if the previous job finished minutes after its scheduled time', function () {
    $this->travelTo(CarbonImmutable::parse('2026-12-04 18:00:10 UTC'));
    $this->state->update(['last_success_at' => now()->setTime(15, 4, 25)]);
    $this->artisan('analytics:dispatch-publication-discovery')->assertSuccessful();
    Bus::assertDispatchedTimes(DiscoverAccountPublications::class, 1);
});
