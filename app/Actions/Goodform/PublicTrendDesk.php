<?php

declare(strict_types=1);

namespace App\Actions\Goodform;

use App\Services\Goodform\CollectTrendSource;
use App\Services\Goodform\TrendSource;
use Carbon\CarbonImmutable;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\RequestException;
use Illuminate\Support\Facades\Cache;
use JsonException;
use RuntimeException;
use Symfony\Component\HttpFoundation\Response;

/**
 * One application-wide public snapshot. Neither a workspace nor a connected
 * account is part of the collector or cache key.
 */
final class PublicTrendDesk
{
    private const string CACHE = 'goodform:public-trend-desk:v1';

    private const int STALE_SECONDS = 1800;

    private const int RETENTION_SECONDS = 86400;

    private const array UNCOVERED = ['instagram' => 'Instagram', 'tiktok' => 'TikTok', 'facebook' => 'Facebook', 'pinterest' => 'Pinterest', 'tumblr' => 'Tumblr'];

    public function __construct(private readonly CollectTrendSource $collector) {}

    public function refresh(): void
    {
        Cache::lock(self::CACHE.':refresh', 180)->get(function (): void {
            $now = now()->toImmutable()->utc();
            $previous = Cache::get(self::CACHE, []);
            $sources = [];

            foreach (TrendSource::cases() as $source) {
                if (! $source->isConfigured()) {
                    continue;
                }

                $state = $this->sourceState($previous, $source, $now->getTimestamp());

                if ($state['retry_at'] > $now->getTimestamp()) {
                    $sources[$source->value] = $state;

                    continue;
                }

                $sources[$source->value] = $this->collect($source, $state, $now);
            }

            if ($sources === []) {
                Cache::forget(self::CACHE);

                return;
            }

            Cache::put(self::CACHE, ['checked_at' => $now->getTimestamp(), 'sources' => $sources], self::RETENTION_SECONDS);
        });
    }

    /**
     * @return array{checked_at: string|null, fetched_at: string|null, health_status: 'fresh'|'stale_fallback'|'degraded', sources: list<array<string, mixed>>}
     */
    public function snapshot(): array
    {
        $cached = Cache::get(self::CACHE, []);
        $now = now()->getTimestamp();
        $sources = [];
        $hasFresh = false;
        $hasStale = false;

        foreach (TrendSource::cases() as $source) {
            $supported = $source->isConfigured();
            $state = $this->sourceState($cached, $source, $now);
            $status = $supported ? $this->status($state, $now) : 'not_configured';

            if (in_array($status, ['included', 'partial'], true)) {
                $hasFresh = true;
            } elseif ($status === 'stale') {
                $hasStale = true;
            }

            $sources[] = [
                'key' => $source->value,
                'name' => $source->label(),
                'method' => $source->method(),
                'scope' => $supported ? $source->scope() : null,
                'status' => $status,
                'observed_at' => $supported ? $this->date($state['observed_at']) : null,
                'issue' => $supported ? $state['issue'] : null,
                'items' => $supported ? $this->items($source, $state) : [],
            ];
        }

        foreach (self::UNCOVERED as $key => $name) {
            $sources[] = [
                'key' => $key,
                'name' => $name,
                'status' => 'unsupported',
                'method' => null,
                'scope' => null,
                'observed_at' => null,
                'issue' => null,
                'items' => [],
            ];
        }

        $checkedAt = $this->date(data_get($cached, 'checked_at'));
        $healthStatus = $hasFresh ? 'fresh' : ($hasStale ? 'stale_fallback' : 'degraded');

        return [
            'checked_at' => $checkedAt,
            'fetched_at' => $checkedAt,
            'health_status' => $healthStatus,
            'sources' => $sources,
        ];
    }

    /**
     * Public context for on-demand hosted Brain briefs. Reddit display data is
     * kept within the desk until its approved access covers third-party sharing.
     *
     * @return list<array{id: string, platform: string, title: string, url: string, category: string, metrics: array<string, int>, observed_at: string}>
     */
    public function freshEvidence(): array
    {
        $evidence = [];

        foreach ($this->snapshot()['sources'] as $source) {
            if (! in_array($source['status'], ['included', 'partial'], true)) {
                continue;
            }

            if ($source['key'] === TrendSource::Reddit->value) {
                continue;
            }

            foreach ($source['items'] as $item) {
                $evidence[] = [
                    ...$item,
                    'platform' => $source['name'],
                    'observed_at' => $source['observed_at'],
                ];
            }
        }

        return $evidence;
    }

    /**
     * @param  array<string, mixed>  $snapshot
     * @return array{scope: string, observed_at: int|null, items: list<array<string, mixed>>, partial: bool, issue: string|null, retry_at: int}
     */
    private function sourceState(array $snapshot, TrendSource $source, int $now): array
    {
        $scope = $source->scope();
        $state = data_get($snapshot, "sources.{$source->value}");

        if (! is_array($state) || $state['scope'] !== $scope) {
            return [
                'scope' => $scope,
                'observed_at' => null,
                'items' => [],
                'partial' => false,
                'issue' => null,
                'retry_at' => 0,
            ];
        }

        if ($state['observed_at'] !== null && $state['observed_at'] <= $now - self::RETENTION_SECONDS) {
            $state['observed_at'] = null;
            $state['items'] = [];
            $state['partial'] = false;
        }

        return $state;
    }

    /**
     * @param  array{scope: string, observed_at: int|null, items: list<array<string, mixed>>, partial: bool, issue: string|null, retry_at: int}  $previous
     * @return array{scope: string, observed_at: int|null, items: list<array<string, mixed>>, partial: bool, issue: string|null, retry_at: int}
     */
    private function collect(TrendSource $source, array $previous, CarbonImmutable $now): array
    {
        try {
            $result = $this->collector->execute($source, $now);
        } catch (RequestException $exception) {
            return [
                ...$previous,
                'issue' => $this->requestIssue($exception),
                'retry_at' => $this->retryAt($exception, $now),
            ];
        } catch (ConnectionException|JsonException|RuntimeException) {
            // Provider errors may contain authorization headers or response data.
            return [...$previous, 'issue' => 'unavailable'];
        }

        return [
            ...$previous,
            'observed_at' => $now->getTimestamp(),
            'items' => $result['items'],
            'partial' => $result['partial'],
            'issue' => null,
            'retry_at' => 0,
        ];
    }

    private function requestIssue(RequestException $exception): string
    {
        return match ($exception->response->status()) {
            Response::HTTP_UNAUTHORIZED, Response::HTTP_FORBIDDEN => 'access_denied',
            Response::HTTP_TOO_MANY_REQUESTS => 'rate_limited',
            default => 'unavailable',
        };
    }

    private function retryAt(RequestException $exception, CarbonImmutable $now): int
    {
        if ($exception->response->status() !== Response::HTTP_TOO_MANY_REQUESTS) {
            return 0;
        }

        $header = $exception->response->header('Retry-After');
        $seconds = ctype_digit($header) ? (int) $header : 900;

        return $now->addSeconds(max(30, min(86400, $seconds)))->getTimestamp();
    }

    /** @param array{observed_at: int|null, items: list<array<string, mixed>>, partial: bool, issue: string|null} $state */
    private function status(array $state, int $now): string
    {
        if ($state['issue'] !== null) {
            return $state['items'] === [] ? 'unavailable' : 'stale';
        }

        if ($state['observed_at'] === null) {
            return 'waiting';
        }

        if ($state['observed_at'] <= $now - self::STALE_SECONDS) {
            return 'stale';
        }

        if ($state['items'] === []) {
            return 'no_signals';
        }

        return $state['partial'] ? 'partial' : 'included';
    }

    /**
     * @param  array{items: list<array<string, mixed>>}  $state
     * @return list<array<string, mixed>>
     */
    private function items(TrendSource $source, array $state): array
    {
        $items = [];

        foreach ($state['items'] as $item) {
            $items[] = [
                ...$item,
                'id' => "{$source->value}:{$item['id']}",
            ];
        }

        return $items;
    }

    private function date(?int $timestamp): ?string
    {
        if ($timestamp === null) {
            return null;
        }

        return CarbonImmutable::createFromTimestampUTC($timestamp)->toIso8601String();
    }
}
