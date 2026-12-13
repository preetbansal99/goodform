<?php

declare(strict_types=1);

use App\Actions\Goodform\PublicTrendDesk;
use App\Jobs\RefreshGoodformPublicTrends;
use App\Models\User;
use App\Models\Workspace;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use Inertia\Testing\AssertableInertia as Assert;

beforeEach(function (): void {
    config([
        'goodform_trends.reddit.access_token' => null,
        'goodform_trends.reddit.client_id' => null,
        'goodform_trends.reddit.refresh_token' => null,
        'goodform_trends.reddit.user_agent' => null,
        'goodform_trends.youtube.api_key' => null,
        'goodform_trends.youtube.region' => 'US',
        'goodform_trends.twitch.client_id' => null,
        'goodform_trends.twitch.access_token' => null,
        'goodform_trends.kick.access_token' => null,
        'goodform_trends.x.bearer_token' => null,
        'goodform_trends.x.woeid' => '1',
    ]);
});

/** @return array<string, mixed> */
function trendDeskSource(PublicTrendDesk $desk, string $key): array
{
    return collect($desk->snapshot()['sources'])->firstWhere('key', $key);
}

/** @return array<string, mixed> */
function trendDeskVideo(string $title): array
{
    return [
        'id' => 'abcdefghijk',
        'snippet' => ['title' => $title],
        'statistics' => ['viewCount' => '17000', 'likeCount' => '26', 'commentCount' => 0],
        'url' => 'https://example.com/untrusted-provider-url',
    ];
}

test('trend collection leaves unconfigured sources untouched', function () {
    $desk = app(PublicTrendDesk::class);

    (new RefreshGoodformPublicTrends)->handle($desk);

    Http::assertNothingSent();
    expect($desk->snapshot()['checked_at'])->toBeNull();
    expect(trendDeskSource($desk, 'youtube')['status'])->toBe('not_configured');
    expect(trendDeskSource($desk, 'tiktok')['status'])->toBe('unsupported');
    expect($desk->freshEvidence())->toBe([]);
});

test('configured sources produce bounded public evidence in stable source order', function () {
    $this->travelTo(now()->startOfMinute());
    config([
        'goodform_trends.reddit.client_id' => 'reddit-application-test',
        'goodform_trends.reddit.client_secret' => 'reddit-client-secret-test',
        'goodform_trends.reddit.refresh_token' => 'reddit-refresh-test',
        'goodform_trends.reddit.user_agent' => 'web:GoodformTests:1.0 (by /u/testing)',
        'goodform_trends.youtube.api_key' => 'youtube-test-key',
        'goodform_trends.twitch.client_id' => 'twitch-application-test',
        'goodform_trends.twitch.access_token' => 'twitch-token-test',
        'goodform_trends.kick.access_token' => 'kick-token-test',
        'goodform_trends.x.bearer_token' => 'x-token-test',
    ]);
    $reddit = config('goodform_trends.reddit.api').'/r/popular/hot';
    $redditToken = config('goodform_trends.reddit.oauth').'/api/v1/access_token';
    $youtube = config('trypost.platforms.youtube.data_api').'/videos';
    $twitch = config('goodform_trends.twitch.api').'/streams';
    $kick = config('goodform_trends.kick.api').'/livestreams';
    $x = config('trypost.platforms.x.api').'/trends/by/woeid/1';
    $discussion = ['title' => 'A discussion', 'created_utc' => now()->subHour()->getTimestamp(), 'score' => 20, 'num_comments' => 4, 'subreddit' => 'testing'];
    Http::fake([
        $redditToken => Http::response(['access_token' => 'reddit-refreshed-test']),
        "{$reddit}*" => Http::response(['data' => ['children' => [
            ['data' => [...$discussion, 'id' => 'b12']],
            ['data' => [...$discussion, 'id' => 'a12']],
            ['data' => [...$discussion, 'id' => 'mature', 'over_18' => true]],
        ]]]),
        "{$youtube}*" => Http::response(['items' => array_fill(0, 21, trendDeskVideo('A video'))]),
        "{$twitch}*" => Http::response(['data' => [
            ['id' => 'one', 'user_login' => 'live_channel', 'title' => 'A stream', 'viewer_count' => 42],
            ['id' => 'two', 'user_login' => 'another_channel', 'title' => 'Mature', 'is_mature' => true],
        ]]),
        "{$kick}*" => Http::response(['data' => [
            ['id' => '5743dc14-edb8-481b-910c-2a59a3277224', 'channel' => ['slug' => 'channel-test'], 'title' => 'An active stream', 'viewer_count' => 13],
        ]]),
        "{$x}*" => Http::response(['data' => [['trend_name' => '#Public topic', 'tweet_count' => 124]]]),
    ]);
    $desk = app(PublicTrendDesk::class);

    (new RefreshGoodformPublicTrends)->handle($desk);

    expect(array_column(trendDeskSource($desk, 'reddit')['items'], 'id'))->toBe(['reddit:a12', 'reddit:b12']);
    expect(trendDeskSource($desk, 'youtube')['items'])->toBe([[
        'id' => 'youtube:abcdefghijk',
        'title' => 'A video',
        'url' => 'https://www.youtube.com/watch?v=abcdefghijk',
        'category' => '',
        'metrics' => ['views' => 17000, 'likes' => 26, 'comments' => 0],
    ]]);
    expect(array_column(trendDeskSource($desk, 'twitch')['items'], 'url'))->toBe(['https://www.twitch.tv/live_channel']);
    expect(array_column(trendDeskSource($desk, 'kick')['items'], 'url'))->toBe(['https://kick.com/channel-test']);
    expect(array_column(trendDeskSource($desk, 'x')['items'], 'url'))->toBe(['https://x.com/search?q=%23Public%20topic']);
    expect(array_column($desk->freshEvidence(), 'platform'))->toBe(['X', 'YouTube', 'Twitch', 'Kick']);
    Http::assertSentCount(6);
    Http::assertSent(fn (Request $request): bool => $request->url() === $redditToken && $request['refresh_token'] === 'reddit-refresh-test');
    Http::assertSent(fn (Request $request): bool => str_starts_with($request->url(), $reddit) && $request->hasHeader('Authorization', 'Bearer reddit-refreshed-test'));
    Http::assertSent(fn (Request $request): bool => str_starts_with($request->url(), $youtube)
        && $request->hasHeader('X-Goog-Api-Key', 'youtube-test-key')
        && ! str_contains($request->url(), 'youtube-test-key'));
});

test('a rate limited source keeps its last good sample while other sources update', function () {
    $this->travelTo(now()->startOfMinute());
    config([
        'goodform_trends.youtube.api_key' => 'youtube-test-key',
        'goodform_trends.x.bearer_token' => 'x-token-test',
    ]);
    $youtube = config('trypost.platforms.youtube.data_api').'/videos';
    $x = config('trypost.platforms.x.api').'/trends/by/woeid/1';
    $video = trendDeskVideo('Last seen video');
    unset($video['statistics']['likeCount']);
    Http::fake([
        "{$youtube}*" => Http::sequence()
            ->push(['items' => [$video]])
            ->push(['error' => 'private provider details'], 429, ['Retry-After' => '3600']),
        "{$x}*" => Http::sequence()
            ->push(['data' => [['trend_name' => 'First topic', 'tweet_count' => 3]]])
            ->push(['data' => [['trend_name' => 'Second topic', 'tweet_count' => 6]]])
            ->push(['data' => [['trend_name' => 'Third topic', 'tweet_count' => 9]]]),
    ]);
    $desk = app(PublicTrendDesk::class);
    $desk->refresh();
    $first = trendDeskSource($desk, 'youtube');
    expect($first['status'])->toBe('partial');
    expect($first['items'][0]['metrics'])->not->toHaveKey('likes');

    $this->travel(15)->minutes();
    $desk->refresh();
    $this->travel(15)->minutes();
    $desk->refresh();

    $fallback = trendDeskSource($desk, 'youtube');
    expect($fallback['issue'])->toBe('rate_limited');
    expect($fallback['status'])->toBe('stale');
    expect($fallback['items'])->toBe($first['items']);
    expect($fallback['observed_at'])->toBe($first['observed_at']);
    expect(trendDeskSource($desk, 'x')['items'][0]['title'])->toBe('Third topic');
    expect(array_column($desk->freshEvidence(), 'platform'))->toBe(['X']);
    expect(json_encode($desk->snapshot()))->not->toContain('private provider details');
    Http::assertSentCount(5);
});

test('invalid provider payload keeps last good evidence until the retention window elapses', function () {
    $this->travelTo(now()->startOfMinute());
    config(['goodform_trends.youtube.api_key' => 'youtube-test-key']);
    $youtube = config('trypost.platforms.youtube.data_api').'/videos';
    Http::fake([
        "{$youtube}*" => Http::sequence()
            ->push(['items' => [trendDeskVideo('Known video')]])
            ->push(['items' => [['title' => 'Malformed video']]]),
    ]);
    $desk = app(PublicTrendDesk::class);
    $desk->refresh();

    $this->travel(20)->minutes();
    $desk->refresh();
    $fallback = trendDeskSource($desk, 'youtube');
    $this->travel(24)->hours();
    $expired = trendDeskSource($desk, 'youtube');

    expect($fallback['status'])->toBe('stale');
    expect($fallback['items'][0]['title'])->toBe('Known video');
    expect($expired['status'])->toBe('waiting');
    expect($expired['items'])->toBe([]);
    Http::assertSentCount(2);
});

test('workspace readers share the cached public result without requesting providers', function () {
    config(['goodform_trends.youtube.api_key' => 'youtube-test-key']);
    $youtube = config('trypost.platforms.youtube.data_api').'/videos';
    Http::fake(["{$youtube}*" => Http::response(['items' => [trendDeskVideo('Shared public video')]])]);
    app(PublicTrendDesk::class)->refresh();

    foreach (range(1, 2) as $index) {
        $user = User::factory()->create();
        $workspace = Workspace::factory()->create(['user_id' => $user->id, 'name' => "Private workspace {$index}"]);
        $user->update(['current_workspace_id' => $workspace->id]);

        $this->actingAs($user)
            ->get(route('app.goodform.trends'))
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page
                ->component('goodform/Trends')
                ->where('snapshot', app(PublicTrendDesk::class)->snapshot())
                ->etc());
    }

    Http::assertSentCount(1);
});
