<?php

declare(strict_types=1);

use App\Actions\Goodform\PublicTrendDesk;
use App\Models\User;
use App\Models\Workspace;
use App\Services\Goodform\CollectTrendSource;
use App\Services\Goodform\TrendSource;
use Carbon\CarbonImmutable;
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
        'goodform_trends.youtube.channels' => [],
        'goodform_trends.youtube.feed_url' => 'https://www.youtube.com/feeds/videos.xml',
        'goodform_trends.twitch.client_id' => null,
        'goodform_trends.twitch.access_token' => null,
        'goodform_trends.twitch.public_fallback' => false,
        'goodform_trends.twitch.gql_api' => 'https://gql.twitch.tv/gql',
        'goodform_trends.twitch.gql_client_id' => 'kimne78kx3ncx6brgo4mv6wki5h1ko',
        'goodform_trends.kick.access_token' => null,
        'goodform_trends.x.bearer_token' => null,
        'goodform_trends.x.woeid' => '1',
    ]);
});

/**
 * @param  list<array{id: string, title: string, author?: string, published?: string, updated?: string, views?: string|null}>  $entries
 */
function youtubeAtomFeed(array $entries, string $feedAuthor = 'Default Channel'): string
{
    $entryXml = '';

    foreach ($entries as $entry) {
        $authorXml = isset($entry['author']) ? "<author><name>{$entry['author']}</name></author>" : '';
        $publishedXml = isset($entry['published']) ? "<published>{$entry['published']}</published>" : '';
        $updatedXml = isset($entry['updated']) ? "<updated>{$entry['updated']}</updated>" : '';
        $viewsXml = isset($entry['views'])
            ? "<media:group><media:community><media:statistics views=\"{$entry['views']}\"/></media:community></media:group>"
            : '';

        $entryXml .= <<<XML
            <entry>
                <yt:videoId>{$entry['id']}</yt:videoId>
                <title>{$entry['title']}</title>
                {$authorXml}
                {$publishedXml}
                {$updatedXml}
                {$viewsXml}
            </entry>
        XML;
    }

    return <<<XML
        <?xml version="1.0" encoding="UTF-8"?>
        <feed xmlns:yt="http://www.youtube.com/xml/schemas/2015" xmlns:media="http://search.yahoo.com/mrss/" xmlns="http://www.w3.org/2005/Atom">
            <title>{$feedAuthor}</title>
            <author><name>{$feedAuthor}</name></author>
            {$entryXml}
        </feed>
    XML;
}

function trendWorkspaceUser(): User
{
    $user = User::factory()->create();
    $workspace = Workspace::factory()->create(['user_id' => $user->id, 'name' => 'Trend workspace']);
    $user->update(['current_workspace_id' => $workspace->id]);

    return $user;
}

/** @return array<string, mixed> */
function trendSourceSnapshot(PublicTrendDesk $desk, string $key): array
{
    return collect($desk->snapshot()['sources'])->firstWhere('key', $key);
}

test('refresh route refreshes public trends, redirects 303, enforces auth/workspace policy, and throttles', function () {
    $channelId = 'UC0123456789abcdefghijkl';
    config(['goodform_trends.youtube.channels' => [$channelId]]);

    $feedUrl = config('goodform_trends.youtube.feed_url');
    Http::fake([
        "{$feedUrl}*" => Http::response(youtubeAtomFeed([
            ['id' => 'video123456', 'title' => 'Fresh upload', 'author' => 'Creator Studio', 'published' => '2026-12-06T12:00:00Z', 'views' => '4500'],
        ])),
    ]);

    // Unauthenticated user is redirected to login
    $this->post(route('goodform.trends.refresh'))
        ->assertRedirect(route('login'));

    // User whose current workspace belongs to another account is forbidden
    $outsider = User::factory()->create();
    $foreignWorkspace = Workspace::factory()->create();
    $outsider->update(['current_workspace_id' => $foreignWorkspace->id]);

    $this->actingAs($outsider)
        ->post(route('goodform.trends.refresh'))
        ->assertForbidden();

    Http::assertNothingSent();

    // Authorized workspace member refreshes cache and receives 303 redirect
    $member = trendWorkspaceUser();

    $this->actingAs($member)
        ->post(route('goodform.trends.refresh'))
        ->assertRedirect(route('app.goodform.trends'))
        ->assertStatus(303);

    Http::assertSentCount(1);

    $this->actingAs($member)
        ->get(route('app.goodform.trends'))
        ->assertOk()
        ->assertInertia(fn (Assert $page) => $page
            ->component('goodform/Trends')
            ->where('snapshot.sources.2.key', 'youtube')
            ->where('snapshot.sources.2.status', 'included')
            ->where('snapshot.sources.2.items.0.id', 'youtube:video123456')
            ->etc());

    // Throttle allows 6 requests per minute and rejects the 7th with 429
    foreach (range(2, 6) as $attempt) {
        $this->actingAs($member)
            ->post(route('goodform.trends.refresh'))
            ->assertStatus(303);
    }

    $this->actingAs($member)
        ->post(route('goodform.trends.refresh'))
        ->assertTooManyRequests();
});

test('youtubeChannels validates UC ids, trims, supports string or array, deduplicates, and caps at 10', function () {
    $valid = array_map(
        fn (int $i): string => sprintf('UC%02dabcdefghijklmnopqrst', $i),
        range(1, 12),
    );

    config([
        'goodform_trends.youtube.channels' => implode(',', [
            " {$valid[0]} ",
            'not-a-uc-channel',
            'UCtooShort',
            $valid[0],
            'UCinvalidChar$1234567890',
            ...array_slice($valid, 1),
        ]),
    ]);

    expect(TrendSource::YouTube->youtubeChannels())
        ->toHaveCount(10)
        ->toBe(array_slice($valid, 0, 10));

    config(['goodform_trends.youtube.channels' => [' bad ', $valid[1], $valid[1], $valid[2]]]);

    expect(TrendSource::YouTube->youtubeChannels())->toBe([$valid[1], $valid[2]]);
    expect(TrendSource::YouTube->usesYouTubeRss())->toBeTrue();
    expect(TrendSource::YouTube->isConfigured())->toBeTrue();
});

test('youtube atom rss parses entries, omits missing stats cleanly, deduplicates, sorts newest-first, and caps to limit', function () {
    $channelA = 'UC0000000000000000000001';
    $channelB = 'UC0000000000000000000002';
    config(['goodform_trends.youtube.channels' => [$channelA, $channelB]]);

    $entriesA = [];
    foreach (range(1, 15) as $i) {
        $entriesA[] = [
            'id' => sprintf('vidA%07d', $i),
            'title' => "Channel A Video {$i}",
            'author' => 'Channel A',
            'published' => sprintf('2026-12-01T%02d:00:00Z', $i),
        ];
    }

    // Duplicate ID with vidA0000001 and a newer entry using <updated> fallback + views
    $entriesB = [
        [
            'id' => 'vidA0000001',
            'title' => 'Duplicate Video',
            'author' => 'Channel B',
            'published' => '2026-12-01T01:00:00Z',
            'views' => '999',
        ],
        [
            'id' => 'vidB_tie_02',
            'title' => 'Tie B',
            'updated' => '2026-12-06T15:00:00Z',
            'views' => '1200',
        ],
        [
            'id' => 'vidB_tie_01',
            'title' => 'Tie A',
            'published' => '2026-12-06T15:00:00Z',
        ],
    ];
    foreach (range(1, 10) as $i) {
        $entriesB[] = [
            'id' => sprintf('vidB%07d', $i),
            'title' => "Channel B Video {$i}",
            'author' => 'Channel B',
            'published' => sprintf('2026-12-05T%02d:00:00Z', $i),
            'views' => (string) ($i * 100),
        ];
    }

    $feedUrl = config('goodform_trends.youtube.feed_url');
    Http::fake([
        "{$feedUrl}?channel_id={$channelA}" => Http::response(youtubeAtomFeed($entriesA, 'Channel A')),
        "{$feedUrl}?channel_id={$channelB}" => Http::response(youtubeAtomFeed($entriesB, 'Channel B')),
    ]);

    $result = app(CollectTrendSource::class)->execute(TrendSource::YouTube, CarbonImmutable::now());

    expect($result['partial'])->toBeFalse();
    expect($result['items'])->toHaveCount(CollectTrendSource::LIMIT);
    // Deterministic id tie-breaker at 2026-12-06T15:00:00Z puts vidB_tie_01 before vidB_tie_02
    expect($result['items'][0])->toBe([
        'id' => 'vidB_tie_01',
        'title' => 'Tie A',
        'url' => 'https://www.youtube.com/watch?v=vidB_tie_01',
        'category' => 'Channel B',
        'metrics' => [],
    ]);
    expect($result['items'][1])->toBe([
        'id' => 'vidB_tie_02',
        'title' => 'Tie B',
        'url' => 'https://www.youtube.com/watch?v=vidB_tie_02',
        'category' => 'Channel B',
        'metrics' => ['views' => 1200],
    ]);
    expect(array_unique(array_column($result['items'], 'id')))->toHaveCount(CollectTrendSource::LIMIT);

    Http::assertSent(fn (Request $request): bool => $request->hasHeader('Accept', 'application/atom+xml, application/xml, text/xml'));
});

test('youtube atom rss rejects DOCTYPE and ENTITY declarations', function (string $maliciousXml) {
    $channelId = 'UC0000000000000000000001';
    config(['goodform_trends.youtube.channels' => [$channelId]]);
    $feedUrl = config('goodform_trends.youtube.feed_url');

    Http::fake([
        "{$feedUrl}*" => Http::response($maliciousXml),
    ]);

    expect(fn () => app(CollectTrendSource::class)->execute(TrendSource::YouTube, CarbonImmutable::now()))
        ->toThrow(UnexpectedValueException::class);

    $desk = app(PublicTrendDesk::class);
    $desk->refresh();
    $youtube = trendSourceSnapshot($desk, 'youtube');
    expect($youtube['status'])->toBe('unavailable')
        ->and($youtube['issue'])->toBe('unavailable');
})->with([
    'doctype' => '<?xml version="1.0"?><!DOCTYPE feed [<!ENTITY xxe SYSTEM "file:///etc/passwd">]><feed xmlns="http://www.w3.org/2005/Atom"></feed>',
    'entity' => '<?xml version="1.0"?><!entity foo "bar"><feed xmlns="http://www.w3.org/2005/Atom"></feed>',
]);

test('youtube atom rss handles partial channel failures and throws when all channels fail or yield zero items on error', function () {
    $channelA = 'UC0000000000000000000001';
    $channelB = 'UC0000000000000000000002';
    config(['goodform_trends.youtube.channels' => [$channelA, $channelB]]);
    $feedUrl = config('goodform_trends.youtube.feed_url');

    // One succeeds, one fails -> partial = true with surviving items;
    // then one returns empty feed (0 items), one fails with 429 -> throws RequestException
    Http::fake([
        "{$feedUrl}?channel_id={$channelA}" => Http::sequence()
            ->push(youtubeAtomFeed([
                ['id' => 'goodVideo11', 'title' => 'Surviving video', 'published' => '2026-12-06T10:00:00Z'],
            ], 'Channel A'))
            ->push(youtubeAtomFeed([], 'Empty Channel')),
        "{$feedUrl}?channel_id={$channelB}" => Http::sequence()
            ->push('server error', 500)
            ->push('rate limited', 429),
    ]);

    $result = app(CollectTrendSource::class)->execute(TrendSource::YouTube, CarbonImmutable::now());
    expect($result['partial'])->toBeTrue()
        ->and(array_column($result['items'], 'id'))->toBe(['goodVideo11']);

    $desk = app(PublicTrendDesk::class);
    $desk->refresh();
    $youtube = trendSourceSnapshot($desk, 'youtube');
    expect($youtube['status'])->toBe('unavailable')
        ->and($youtube['issue'])->toBe('rate_limited');
});

test('official youtube data api takes precedence over atom rss channels when api_key is configured', function () {
    config([
        'goodform_trends.youtube.api_key' => 'yt-api-key',
        'goodform_trends.youtube.channels' => ['UC0000000000000000000001'],
    ]);

    expect(TrendSource::YouTube->usesYouTubeApi())->toBeTrue()
        ->and(TrendSource::YouTube->usesYouTubeRss())->toBeFalse()
        ->and(TrendSource::YouTube->scope())->toBe('Region US');

    $youtubeApi = config('trypost.platforms.youtube.data_api').'/videos';
    Http::fake([
        "{$youtubeApi}*" => Http::response([
            'items' => [[
                'id' => 'apiVideo123',
                'snippet' => ['title' => 'Official API Video'],
                'statistics' => ['viewCount' => '500', 'likeCount' => '20', 'commentCount' => '2'],
            ]],
        ]),
    ]);

    $result = app(CollectTrendSource::class)->execute(TrendSource::YouTube, CarbonImmutable::now());

    expect($result['items'][0]['id'])->toBe('apiVideo123');
    Http::assertSentCount(1);
    Http::assertSent(fn (Request $request): bool => str_starts_with($request->url(), $youtubeApi));
});

test('twitch public gql fallback normalizes streams and official helix api takes precedence when configured', function () {
    config([
        'goodform_trends.twitch.public_fallback' => true,
    ]);

    expect(TrendSource::Twitch->usesTwitchApi())->toBeFalse()
        ->and(TrendSource::Twitch->usesTwitchPublicFallback())->toBeTrue()
        ->and(TrendSource::Twitch->isConfigured())->toBeTrue();

    $gqlApi = config('goodform_trends.twitch.gql_api');
    Http::fake([
        $gqlApi => Http::response([
            'data' => [
                'streams' => [
                    'edges' => [
                        [
                            'node' => [
                                'id' => '9001',
                                'title' => 'Building Live',
                                'viewersCount' => 340,
                                'broadcaster' => ['login' => 'builder_dev', 'displayName' => 'Builder'],
                                'game' => ['displayName' => 'Software and Game Development', 'name' => 'Dev'],
                            ],
                        ],
                        [
                            'node' => [
                                'id' => '9002',
                                'title' => 'Mature Stream',
                                'viewersCount' => 99,
                                'isMature' => true,
                                'broadcaster' => ['login' => 'mature_dev'],
                                'game' => ['displayName' => 'Just Chatting'],
                            ],
                        ],
                    ],
                ],
            ],
        ]),
    ]);

    $result = app(CollectTrendSource::class)->execute(TrendSource::Twitch, CarbonImmutable::now());

    expect($result['partial'])->toBeFalse()
        ->and($result['items'])->toBe([[
            'id' => '9001',
            'title' => 'Building Live',
            'url' => 'https://www.twitch.tv/builder_dev',
            'category' => 'Software and Game Development',
            'metrics' => ['viewers' => 340],
        ]]);

    Http::assertSent(fn (Request $request): bool => $request->method() === 'POST'
        && $request->url() === $gqlApi
        && $request->hasHeader('Client-Id', config('goodform_trends.twitch.gql_client_id'))
        && str_contains((string) $request['query'], 'streams(first: $first)'));

    // Official Helix API takes precedence when access_token + client_id are present
    config([
        'goodform_trends.twitch.access_token' => 'helix-token',
        'goodform_trends.twitch.client_id' => 'helix-client',
        'goodform_trends.twitch.public_fallback' => true,
    ]);

    expect(TrendSource::Twitch->usesTwitchApi())->toBeTrue()
        ->and(TrendSource::Twitch->usesTwitchPublicFallback())->toBeFalse();

    $helixApi = config('goodform_trends.twitch.api').'/streams';
    Http::fake([
        "{$helixApi}*" => Http::response([
            'data' => [[
                'id' => 'helix1',
                'user_login' => 'helix_streamer',
                'title' => 'Helix Stream',
                'game_name' => 'Science & Technology',
                'viewer_count' => 880,
            ]],
        ]),
    ]);

    $helixResult = app(CollectTrendSource::class)->execute(TrendSource::Twitch, CarbonImmutable::now());
    expect($helixResult['items'][0]['id'])->toBe('helix1');
    Http::assertSent(fn (Request $request): bool => $request->method() === 'GET' && str_starts_with($request->url(), $helixApi));
});

test('cache invalidates automatically when youtube channels or mode or twitch mode switches', function () {
    $channelA = 'UC0000000000000000000001';
    $channelB = 'UC0000000000000000000002';
    $feedUrl = config('goodform_trends.youtube.feed_url');
    $youtubeApi = config('trypost.platforms.youtube.data_api').'/videos';
    $gqlApi = config('goodform_trends.twitch.gql_api');
    $helixApi = config('goodform_trends.twitch.api').'/streams';

    config([
        'goodform_trends.youtube.channels' => [$channelA],
        'goodform_trends.twitch.public_fallback' => true,
    ]);

    Http::fake([
        "{$feedUrl}?channel_id={$channelA}" => Http::response(youtubeAtomFeed([
            ['id' => 'rssVideoAAA', 'title' => 'Channel A Video', 'published' => '2026-12-06T10:00:00Z'],
        ])),
        "{$feedUrl}?channel_id={$channelB}" => Http::response(youtubeAtomFeed([
            ['id' => 'rssVideoBBB', 'title' => 'Channel B Video', 'published' => '2026-12-06T11:00:00Z'],
        ])),
        "{$youtubeApi}*" => Http::response([
            'items' => [['id' => 'apiVideo111', 'snippet' => ['title' => 'API Video'], 'statistics' => ['viewCount' => '10']]],
        ]),
        $gqlApi => Http::response([
            'data' => ['streams' => ['edges' => [['node' => [
                'id' => 'gql1',
                'title' => 'GQL Stream',
                'viewersCount' => 50,
                'broadcaster' => ['login' => 'gql_user'],
                'game' => ['name' => 'Art'],
            ]]]]],
        ]),
        "{$helixApi}*" => Http::response([
            'data' => [[
                'id' => 'helix1',
                'user_login' => 'helix_user',
                'title' => 'Helix Stream',
                'game_name' => 'Music',
                'viewer_count' => 75,
            ]],
        ]),
    ]);

    $desk = app(PublicTrendDesk::class);
    $desk->refresh();

    expect(trendSourceSnapshot($desk, 'youtube')['items'][0]['id'])->toBe('youtube:rssVideoAAA')
        ->and(trendSourceSnapshot($desk, 'twitch')['items'][0]['id'])->toBe('twitch:gql1');

    // Switching YouTube channels invalidates YouTube state immediately
    config(['goodform_trends.youtube.channels' => [$channelB]]);
    expect(trendSourceSnapshot($desk, 'youtube')['status'])->toBe('waiting')
        ->and(trendSourceSnapshot($desk, 'youtube')['items'])->toBe([]);

    $desk->refresh();
    expect(trendSourceSnapshot($desk, 'youtube')['items'][0]['id'])->toBe('youtube:rssVideoBBB');

    // Switching YouTube from RSS to API and Twitch from public GQL to Helix API invalidates both
    config([
        'goodform_trends.youtube.api_key' => 'yt-api-key',
        'goodform_trends.twitch.access_token' => 'helix-token',
        'goodform_trends.twitch.client_id' => 'helix-client',
    ]);

    expect(trendSourceSnapshot($desk, 'youtube')['status'])->toBe('waiting')
        ->and(trendSourceSnapshot($desk, 'twitch')['status'])->toBe('waiting');

    $desk->refresh();
    expect(trendSourceSnapshot($desk, 'youtube')['items'][0]['id'])->toBe('youtube:apiVideo111')
        ->and(trendSourceSnapshot($desk, 'twitch')['items'][0]['id'])->toBe('twitch:helix1');
});
