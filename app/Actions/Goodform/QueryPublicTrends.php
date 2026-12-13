<?php

declare(strict_types=1);

namespace App\Actions\Goodform;

use Illuminate\Support\Str;

final class QueryPublicTrends
{
    public const int DEFAULT_LIMIT = 10;

    public const int MAX_LIMIT = 25;

    /**
     * Query the public trend desk snapshot with cursor pagination and verbosity control.
     *
     * @param  array{source?: string|null, query?: string|null, limit?: int|null, cursor?: string|null, verbosity?: string|null}  $filters
     * @return array{
     *     checked_at: string|null,
     *     health_status: string,
     *     source_statuses: list<array{key: string, name: string, status: string, observed_at: string|null, issue: string|null, item_count: int}>,
     *     items: list<array<string, mixed>>,
     *     next_cursor: string|null,
     *     total_matched: int
     * }
     */
    public static function execute(PublicTrendDesk $desk, array $filters = []): array
    {
        $snapshot = $desk->snapshot();
        $sourceFilter = filled($filters['source'] ?? null) ? strtolower(trim((string) $filters['source'])) : null;
        $queryFilter = filled($filters['query'] ?? null) ? Str::lower(trim((string) $filters['query'])) : null;
        $verbosity = ($filters['verbosity'] ?? 'summary') === 'full' ? 'full' : 'summary';
        $limit = max(1, min(self::MAX_LIMIT, (int) ($filters['limit'] ?? self::DEFAULT_LIMIT)));
        $offset = self::decodeCursor($filters['cursor'] ?? null);

        $sourceStatuses = [];
        $matched = [];
        $hasHealthy = false;
        $hasIssues = false;

        foreach ($snapshot['sources'] as $source) {
            $status = (string) $source['status'];
            if (in_array($status, ['included', 'partial'], true)) {
                $hasHealthy = true;
            } elseif (in_array($status, ['stale', 'unavailable'], true)) {
                $hasIssues = true;
            }

            $sourceStatuses[] = [
                'key' => (string) $source['key'],
                'name' => (string) $source['name'],
                'status' => $status,
                'observed_at' => $source['observed_at'] ?? null,
                'issue' => $source['issue'] ?? null,
                'item_count' => count($source['items'] ?? []),
                'available_metrics' => self::availableMetrics((string) $source['key'], (string) ($source['method'] ?? '')),
            ];

            if ($sourceFilter !== null && strtolower((string) $source['key']) !== $sourceFilter) {
                continue;
            }

            foreach ($source['items'] ?? [] as $item) {
                if ($queryFilter !== null) {
                    $haystack = Str::lower(trim(sprintf(
                        '%s %s %s',
                        (string) ($item['title'] ?? ''),
                        (string) ($item['category'] ?? ''),
                        (string) ($source['name'] ?? ''),
                    )));

                    if (! str_contains($haystack, $queryFilter)) {
                        continue;
                    }
                }

                $formatted = [
                    'id' => (string) ($item['id'] ?? ''),
                    'source' => (string) $source['key'],
                    'platform' => (string) $source['name'],
                    'title' => (string) ($item['title'] ?? ''),
                    'category' => (string) ($item['category'] ?? ''),
                    'url' => (string) ($item['url'] ?? ''),
                    'observed_at' => $source['observed_at'] ?? null,
                ];

                if ($verbosity === 'full') {
                    $formatted['metrics'] = $item['metrics'] ?? [];
                    $formatted['source_status'] = $status;
                }

                $matched[] = $formatted;
            }
        }

        $totalMatched = count($matched);
        $pageItems = array_slice($matched, $offset, $limit);
        $nextOffset = $offset + count($pageItems);
        $nextCursor = $nextOffset < $totalMatched ? self::encodeCursor($nextOffset) : null;

        $healthStatus = match (true) {
            $hasHealthy && ! $hasIssues => 'healthy',
            $hasHealthy && $hasIssues => 'degraded',
            $hasIssues => 'unavailable',
            default => 'empty',
        };

        return [
            'checked_at' => $snapshot['checked_at'],
            'fetched_at' => $snapshot['checked_at'],
            'health_status' => $healthStatus,
            'source_statuses' => $sourceStatuses,
            'items' => $pageItems,
            'next_cursor' => $nextCursor,
            'total_matched' => $totalMatched,
        ];
    }

    /**
     * Explicitly expose metric availability per source so agents never hallucinate
     * missing metrics (e.g., views are unavailable on YouTube Atom feeds).
     *
     * @return array<string, bool>
     */
    private static function availableMetrics(string $sourceKey, string $method): array
    {
        if ($sourceKey === 'youtube' && str_contains(strtolower($method), 'atom')) {
            return ['views' => false, 'likes' => false, 'comments' => false];
        }

        return ['views' => true, 'likes' => true, 'comments' => true];
    }

    private static function decodeCursor(?string $cursor): int
    {
        if (! is_string($cursor) || trim($cursor) === '') {
            return 0;
        }

        $decoded = base64_decode($cursor, true);
        if ($decoded === false || ! ctype_digit($decoded)) {
            return 0;
        }

        return max(0, (int) $decoded);
    }

    private static function encodeCursor(int $offset): string
    {
        return base64_encode((string) $offset);
    }
}
