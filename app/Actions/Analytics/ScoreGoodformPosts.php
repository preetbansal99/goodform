<?php

declare(strict_types=1);

namespace App\Actions\Analytics;

class ScoreGoodformPosts
{
    /**
     * Goodform's descriptive score: equal weight for view and engagement
     * percentiles among posts on the same platform, format and observation hour.
     *
     * @param  list<array{id: string, platform: string, format: string, observation_hours: int, views: int, reactions: int, comments: int, shares: int, excerpt: ?string}>  $posts
     * @return list<array<string, mixed>>
     */
    public function execute(array $posts): array
    {
        return array_map(function (array $post) use ($posts): array {
            $cohort = array_values(array_filter($posts, fn (array $candidate): bool =>
                $candidate['platform'] === $post['platform']
                && $candidate['format'] === $post['format']
                && $candidate['observation_hours'] === $post['observation_hours']
                && $candidate['views'] > 0
            ));

            $rate = fn (array $candidate): float => 100 * (
                $candidate['reactions'] + $candidate['comments'] + $candidate['shares']
            ) / $candidate['views'];

            $percentile = static function (float $value, array $values): float {
                $below = count(array_filter($values, fn (float $candidate): bool => $candidate < $value));
                $equal = count(array_filter($values, fn (float $candidate): bool => $candidate === $value));

                return 100 * ($below + 0.5 * $equal) / count($values);
            };

            return [
                ...$post,
                'cohort_size' => count($cohort),
                'engagement_rate' => $post['views'] > 0 ? round($rate($post), 2) : null,
                'score' => count($cohort) >= 3 && $post['views'] > 0
                    ? (int) round(0.5 * $percentile($post['views'], array_column($cohort, 'views'))
                        + 0.5 * $percentile($rate($post), array_map($rate, $cohort)))
                    : null,
            ];
        }, $posts);
    }
}
