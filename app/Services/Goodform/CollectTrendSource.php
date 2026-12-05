<?php

declare(strict_types=1);

namespace App\Services\Goodform;

use Carbon\CarbonImmutable;
use Illuminate\Http\Client\PendingRequest;
use Illuminate\Http\Client\Response;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;
use UnexpectedValueException;

final class CollectTrendSource
{
    public const int LIMIT = 20;

    private const int RESPONSE_LIMIT = 2_000_000;

    /**
     * @return array{items: list<array{id: string, title: string, url: string, category: string, metrics: array<string, int>}>, partial: bool}
     */
    public function execute(TrendSource $source, CarbonImmutable $observedAt): array
    {
        $body = $this->readJson($this->request($source));
        $listing = match ($source) {
            TrendSource::Reddit => data_get($body, 'data.children'),
            TrendSource::YouTube => data_get($body, 'items'),
            TrendSource::Twitch, TrendSource::Kick, TrendSource::X => data_get($body, 'data'),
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
            TrendSource::Twitch => $http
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

            $decoded = json_decode($raw, true, 32, JSON_THROW_ON_ERROR);

            if (! is_array($decoded)) {
                throw new UnexpectedValueException('Expected a JSON object.');
            }

            return $decoded;
        } finally {
            $stream->close();
        }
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
