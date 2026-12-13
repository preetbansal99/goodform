<?php

declare(strict_types=1);

namespace App\Services\Goodform;

use Carbon\CarbonImmutable;
use Illuminate\Http\Client\PendingRequest;
use Illuminate\Http\Client\Response;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;
use SimpleXMLElement;
use Throwable;
use UnexpectedValueException;

final class CollectTrendSource
{
    public const int LIMIT = 20;

    private const int RESPONSE_LIMIT = 2_000_000;

    private const string ATOM_NAMESPACE = 'http://www.w3.org/2005/Atom';

    private const string YOUTUBE_NAMESPACE = 'http://www.youtube.com/xml/schemas/2015';

    private const string MEDIA_NAMESPACE = 'http://search.yahoo.com/mrss/';

    /**
     * @return array{items: list<array{id: string, title: string, url: string, category: string, metrics: array<string, int>}>, partial: bool}
     */
    public function execute(TrendSource $source, CarbonImmutable $observedAt): array
    {
        if ($source === TrendSource::YouTube && $source->usesYouTubeRss()) {
            return $this->collectYouTubeRss();
        }

        $body = $this->readJson($this->request($source));
        $listing = match ($source) {
            TrendSource::Reddit => data_get($body, 'data.children'),
            TrendSource::YouTube => data_get($body, 'items'),
            TrendSource::Twitch => $source->usesTwitchPublicFallback()
                ? $this->twitchGqlListing($body)
                : data_get($body, 'data'),
            TrendSource::Kick, TrendSource::X => data_get($body, 'data'),
        };

        if (! is_array($listing) || ! array_is_list($listing)) {
            throw new UnexpectedValueException('Expected a trend listing.');
        }

        $items = [];
        $partial = filled(data_get($body, 'errors'));

        foreach (array_slice($listing, 0, self::LIMIT) as $row) {
            if (! is_array($row)) {
                $partial = true;

                continue;
            }

            if ($this->excluded($source, $row, $observedAt)) {
                continue;
            }

            $item = match ($source) {
                TrendSource::Reddit => $this->redditItem($row, $observedAt),
                TrendSource::YouTube => $this->youtubeItem($row),
                TrendSource::Twitch => $this->streamItem($row, TrendSource::Twitch),
                TrendSource::Kick => $this->streamItem($row, TrendSource::Kick),
                TrendSource::X => $this->xItem($row),
            };

            if ($item === null) {
                $partial = true;

                continue;
            }

            $partial = $partial || in_array(null, $item['metrics'], true);
            $item['metrics'] = array_filter($item['metrics'], fn (?int $value): bool => $value !== null);
            $items[$item['id']] ??= $item;
        }

        if ($items === [] && $partial) {
            throw new UnexpectedValueException('The trend listing did not contain usable responses.');
        }

        if ($source === TrendSource::Reddit) {
            uasort($items, fn (array $left, array $right): int => ($right['signal'] <=> $left['signal']) ?: ($left['id'] <=> $right['id']));
            $items = array_map(function (array $item): array {
                unset($item['signal']);

                return $item;
            }, $items);
        }

        return ['items' => array_values($items), 'partial' => $partial];
    }

    private function request(TrendSource $source): Response
    {
        $http = $this->http();

        return match ($source) {
            TrendSource::Reddit => $http
                ->withHeader('User-Agent', config('goodform_trends.reddit.user_agent'))
                ->withToken($this->redditToken())
                ->get(config('goodform_trends.reddit.api').'/r/popular/hot', ['limit' => self::LIMIT, 'raw_json' => 1]),
            TrendSource::YouTube => $http
                ->withHeader('X-Goog-Api-Key', config('goodform_trends.youtube.api_key'))
                ->get(config('trypost.platforms.youtube.data_api').'/videos', [
                    'part' => 'snippet,statistics',
                    'chart' => 'mostPopular',
                    'regionCode' => config('goodform_trends.youtube.region'),
                    'maxResults' => self::LIMIT,
                ]),
            TrendSource::Twitch => $source->usesTwitchPublicFallback()
                ? $http
                    ->withHeader('Client-Id', (string) config('goodform_trends.twitch.gql_client_id'))
                    ->post(config('goodform_trends.twitch.gql_api'), [
                        'query' => 'query($first: Int!) { streams(first: $first) { edges { node { id title viewersCount broadcaster { login displayName } game { displayName name } } } } }',
                        'variables' => ['first' => self::LIMIT],
                    ])
                : $http
                    ->withToken(config('goodform_trends.twitch.access_token'))
                    ->withHeader('Client-Id', config('goodform_trends.twitch.client_id'))
                    ->get(config('goodform_trends.twitch.api').'/streams', ['first' => self::LIMIT, 'type' => 'live']),
            TrendSource::Kick => $http
                ->withToken(config('goodform_trends.kick.access_token'))
                ->get(config('goodform_trends.kick.api').'/livestreams', ['limit' => self::LIMIT]),
            TrendSource::X => $http
                ->withToken(config('goodform_trends.x.bearer_token'))
                ->get(config('trypost.platforms.x.api').'/trends/by/woeid/'.config('goodform_trends.x.woeid'), [
                    'max_trends' => self::LIMIT,
                    'trend.fields' => 'trend_name,tweet_count',
                ]),
        };
    }

    private function http(): PendingRequest
    {
        return Http::acceptJson()
            ->connectTimeout(3)
            ->timeout(10)
            ->withoutRedirecting()
            ->withOptions(['stream' => true, 'read_timeout' => 8]);
    }

    private function redditToken(): string
    {
        $token = config('goodform_trends.reddit.access_token');

        if (filled($token)) {
            return $token;
        }

        $response = $this->http()
            ->asForm()
            ->withHeader('User-Agent', config('goodform_trends.reddit.user_agent'))
            ->withBasicAuth(config('goodform_trends.reddit.client_id'), (string) config('goodform_trends.reddit.client_secret'))
            ->post(config('goodform_trends.reddit.oauth').'/api/v1/access_token', [
                'grant_type' => 'refresh_token',
                'refresh_token' => config('goodform_trends.reddit.refresh_token'),
            ]);

        $token = data_get($this->readJson($response), 'access_token');

        if (! is_string($token) || blank($token)) {
            throw new UnexpectedValueException('Reddit did not return an access token.');
        }

        return $token;
    }

    /** @return array<string, mixed> */
    private function readJson(Response $response): array
    {
        $decoded = json_decode($this->readBody($response), true, 32, JSON_THROW_ON_ERROR);

        if (! is_array($decoded)) {
            throw new UnexpectedValueException('Expected a JSON object.');
        }

        return $decoded;
    }

    private function readBody(Response $response): string
    {
        $stream = $response->toPsrResponse()->getBody();

        try {
            $response->throw();

            if (! $response->successful()) {
                throw new UnexpectedValueException('Expected a successful trend response.');
            }

            $raw = '';
            $deadline = hrtime(true) + 10_000_000_000;

            while (! $stream->eof() && strlen($raw) <= self::RESPONSE_LIMIT && hrtime(true) < $deadline) {
                $chunk = $stream->read(min(8192, self::RESPONSE_LIMIT + 1 - strlen($raw)));

                if ($chunk === '') {
                    break;
                }

                $raw .= $chunk;
            }

            if (! $stream->eof() || strlen($raw) > self::RESPONSE_LIMIT) {
                throw new UnexpectedValueException('Trend response exceeds collection bounds.');
            }

            return $raw;
        } finally {
            $stream->close();
        }
    }

    /**
     * @return array{items: list<array{id: string, title: string, url: string, category: string, metrics: array<string, int>}>, partial: bool}
     */
    private function collectYouTubeRss(): array
    {
        $feedUrl = (string) config('goodform_trends.youtube.feed_url');
        $items = [];
        $partial = false;
        $succeeded = 0;
        $failed = 0;
        $lastError = null;

        foreach (TrendSource::YouTube->youtubeChannels() as $channelId) {
            try {
                $response = $this->http()
                    ->accept('application/atom+xml, application/xml, text/xml')
                    ->get($feedUrl, ['channel_id' => $channelId]);

                $document = $this->parseYouTubeAtom($this->readBody($response));
                $succeeded++;
            } catch (Throwable $exception) {
                $failed++;
                $partial = true;
                $lastError = $exception;

                continue;
            }

            $feed = $document->children(self::ATOM_NAMESPACE);
            $feedAuthor = $this->text((string) $feed->author?->name, 100);

            foreach ($feed->entry ?? [] as $entry) {
                $item = $this->youtubeAtomItem($entry, $feedAuthor);

                if ($item === null) {
                    $partial = true;

                    continue;
                }

                $items[$item['id']] ??= $item;
            }
        }

        if ($succeeded === 0 || ($items === [] && ($failed > 0 || $partial))) {
            throw $lastError ?? new UnexpectedValueException('The trend listing did not contain usable responses.');
        }

        uasort($items, fn (array $left, array $right): int => ($right['published_at'] <=> $left['published_at']) ?: ($left['id'] <=> $right['id']));

        $items = array_map(function (array $item): array {
            unset($item['published_at']);

            return $item;
        }, array_slice($items, 0, self::LIMIT, true));

        return ['items' => array_values($items), 'partial' => $partial];
    }

    private function parseYouTubeAtom(string $xml): SimpleXMLElement
    {
        if (preg_match('/<!(?:DOCTYPE|ENTITY)\b/i', $xml) === 1) {
            throw new UnexpectedValueException('Unexpected XML declaration in YouTube Atom feed.');
        }

        $trimmed = ltrim(preg_replace('/^\xEF\xBB\xBF/', '', $xml) ?? $xml);
        $previous = libxml_use_internal_errors(true);

        try {
            $document = simplexml_load_string($trimmed, SimpleXMLElement::class, LIBXML_NONET | LIBXML_NOCDATA);
        } finally {
            libxml_clear_errors();
            libxml_use_internal_errors($previous);
        }

        if (! $document instanceof SimpleXMLElement || $document->getName() !== 'feed' || ! in_array(self::ATOM_NAMESPACE, $document->getNamespaces(), true)) {
            throw new UnexpectedValueException('Expected a valid YouTube Atom feed.');
        }

        return $document;
    }

    /**
     * @return array{id: string, title: string, url: string, category: string, metrics: array<string, int>, published_at: int}|null
     */
    private function youtubeAtomItem(SimpleXMLElement $entry, string $feedAuthor): ?array
    {
        $atom = $entry->children(self::ATOM_NAMESPACE);
        $yt = $entry->children(self::YOUTUBE_NAMESPACE);
        $id = $this->text((string) $yt->videoId, 100);
        $title = $this->text((string) $atom->title);

        if (preg_match('/^[A-Za-z0-9_-]{11}$/D', $id) !== 1 || blank($title)) {
            return null;
        }

        $author = $this->text((string) $atom->author?->name, 100);
        $timestamp = false;

        foreach ([$this->text((string) $atom->published, 64), $this->text((string) $atom->updated, 64)] as $dateRaw) {
            if ($dateRaw !== '' && ($parsed = strtotime($dateRaw)) !== false) {
                $timestamp = $parsed;

                break;
            }
        }

        $media = $entry->children(self::MEDIA_NAMESPACE);
        $viewsAttribute = $media->group?->community?->statistics?->attributes()?->views
            ?? $media->group?->statistics?->attributes()?->views
            ?? $media->statistics?->attributes()?->views;
        $views = $viewsAttribute !== null ? $this->metric((string) $viewsAttribute) : null;

        return [
            'id' => $id,
            'title' => $title,
            'url' => "https://www.youtube.com/watch?v={$id}",
            'category' => $author !== '' ? $author : $feedAuthor,
            'metrics' => $views !== null ? ['views' => $views] : [],
            'published_at' => $timestamp === false ? 0 : $timestamp,
        ];
    }

    /**
     * @param  array<string, mixed>  $body
     * @return list<mixed>|null
     */
    private function twitchGqlListing(array $body): ?array
    {
        $edges = data_get($body, 'data.streams.edges');

        if (! is_array($edges) || ! array_is_list($edges)) {
            return null;
        }

        return array_map(function (mixed $edge): mixed {
            if (! is_array($edge)) {
                return $edge;
            }

            $node = data_get($edge, 'node');

            if (! is_array($node)) {
                return [];
            }

            return [
                'id' => data_get($node, 'id'),
                'title' => data_get($node, 'title'),
                'user_login' => data_get($node, 'broadcaster.login') ?? data_get($node, 'user_login'),
                'game_name' => data_get($node, 'game.displayName') ?? data_get($node, 'game.name') ?? data_get($node, 'game_name'),
                'viewer_count' => data_get($node, 'viewersCount') ?? data_get($node, 'viewer_count'),
                'is_mature' => (bool) (data_get($node, 'isMature') ?? data_get($node, 'broadcaster.broadcastSettings.isMature') ?? data_get($node, 'is_mature', false)),
            ];
        }, $edges);
    }

    /** @param array<string, mixed> $row */
    private function excluded(TrendSource $source, array $row, CarbonImmutable $observedAt): bool
    {
        return match ($source) {
            TrendSource::Reddit => $this->excludedRedditItem(data_get($row, 'data', []), $observedAt),
            TrendSource::Twitch => (bool) data_get($row, 'is_mature'),
            TrendSource::Kick => (bool) data_get($row, 'has_mature_content'),
            TrendSource::YouTube, TrendSource::X => false,
        };
    }

    private function excludedRedditItem(mixed $item, CarbonImmutable $observedAt): bool
    {
        if (data_get($item, 'over_18') || data_get($item, 'stickied') || data_get($item, 'removed_by_category')) {
            return true;
        }

        $createdAt = data_get($item, 'created_utc');

        return is_numeric($createdAt) && $createdAt < $observedAt->subDays(7)->getTimestamp();
    }

    /**
     * @param  array<string, mixed>  $row
     * @return array<string, mixed>|null
     */
    private function redditItem(array $row, CarbonImmutable $observedAt): ?array
    {
        $data = data_get($row, 'data', []);
        $id = $this->text(data_get($data, 'id'), 100);
        $title = $this->text(data_get($data, 'title'));
        $createdAt = data_get($data, 'created_utc');

        if (preg_match('/^[a-z0-9]{1,100}$/D', $id) !== 1 || blank($title)) {
            return null;
        }

        if (! is_numeric($createdAt) || $createdAt > $observedAt->getTimestamp()) {
            return null;
        }

        $score = $this->metric(data_get($data, 'score'), signed: true);
        $comments = $this->metric(data_get($data, 'num_comments'));
        $ageHours = max(($observedAt->getTimestamp() - (float) $createdAt) / 3600, 1);
        $community = $this->text(data_get($data, 'subreddit'), 21);

        return [
            'id' => $id,
            'title' => $title,
            'url' => "https://www.reddit.com/comments/{$id}",
            'category' => "r/{$community}",
            'metrics' => ['net score' => $score, 'comments' => $comments],
            'signal' => log1p(max(0, $score ?? 0) / $ageHours) + 0.7 * log1p(($comments ?? 0) / $ageHours),
        ];
    }

    /**
     * @param  array<string, mixed>  $row
     * @return array<string, mixed>|null
     */
    private function youtubeItem(array $row): ?array
    {
        $id = $this->text(data_get($row, 'id'), 100);
        $title = $this->text(data_get($row, 'snippet.title'));

        if (preg_match('/^[A-Za-z0-9_-]{11}$/D', $id) !== 1 || blank($title)) {
            return null;
        }

        return [
            'id' => $id,
            'title' => $title,
            'url' => "https://www.youtube.com/watch?v={$id}",
            'category' => '',
            'metrics' => [
                'views' => $this->metric(data_get($row, 'statistics.viewCount')),
                'likes' => $this->metric(data_get($row, 'statistics.likeCount')),
                'comments' => $this->metric(data_get($row, 'statistics.commentCount')),
            ],
        ];
    }

    /**
     * @param  array<string, mixed>  $row
     * @return array<string, mixed>|null
     */
    private function streamItem(array $row, TrendSource $source): ?array
    {
        $isKick = $source === TrendSource::Kick;
        $slug = $this->text(data_get($row, $isKick ? 'channel.slug' : 'user_login'), 100);
        $id = $this->text(data_get($row, 'id'), 100);
        $title = $this->text(data_get($row, 'title'));

        if (blank($title) || preg_match('/^[A-Za-z0-9_-]{1,100}$/D', $slug) !== 1 || preg_match('/^[A-Za-z0-9_-]{1,100}$/D', $id) !== 1) {
            return null;
        }

        return [
            'id' => $id,
            'title' => $title,
            'url' => $isKick ? "https://kick.com/{$slug}" : "https://www.twitch.tv/{$slug}",
            'category' => $this->text(data_get($row, $isKick ? 'category.name' : 'game_name'), 100),
            'metrics' => ['viewers' => $this->metric(data_get($row, 'viewer_count'))],
        ];
    }

    /**
     * @param  array<string, mixed>  $row
     * @return array<string, mixed>|null
     */
    private function xItem(array $row): ?array
    {
        $title = $this->text(data_get($row, 'trend_name'));

        if (blank($title)) {
            return null;
        }

        $query = rawurlencode($title);

        return [
            'id' => substr(hash('sha256', $title), 0, 16),
            'title' => $title,
            'url' => "https://x.com/search?q={$query}",
            'category' => '',
            'metrics' => ['reported posts' => $this->metric(data_get($row, 'tweet_count'))],
        ];
    }

    private function text(mixed $value, int $limit = 500): string
    {
        if (! is_string($value)) {
            return '';
        }

        return Str::limit(trim($value), $limit, '');
    }

    private function metric(mixed $value, bool $signed = false): ?int
    {
        if (! is_int($value) && ! is_string($value)) {
            return null;
        }

        $number = filter_var($value, FILTER_VALIDATE_INT, ['options' => [
            'min_range' => $signed ? -9_007_199_254_740_991 : 0,
            'max_range' => 9_007_199_254_740_991,
        ]]);

        return $number === false ? null : $number;
    }
}
