<?php

declare(strict_types=1);

namespace App\Actions\Analytics;

use App\Models\CompetitorAccount;
use App\Models\Post;
use App\Models\Workspace;

final class BuildAnalyticsDiagnostics
{
    /**
     * Build a 7x24 Observed posting times for the latest published posts.
     *
     * @return array{timezone: string, sample_size: int, top_slots: list<array{day: string, hour: int, score: float}>, matrix: array<string, list<float>>}
     */
    public function bestTimeHeatmap(Workspace $workspace, string $timezone = 'UTC'): array
    {
        $days = ['Mon', 'Tue', 'Wed', 'Thu', 'Fri', 'Sat', 'Sun'];
        $matrix = [];
        foreach ($days as $day) {
            $matrix[$day] = array_fill(0, 24, 0.0);
        }

        $posts = Post::query()
            ->where('workspace_id', $workspace->id)
            ->whereNotNull('published_at')
            ->latest('published_at')->limit(250)
            ->get(['published_at']);

        foreach ($posts as $post) {
            $ts = $post->published_at?->copy()->setTimezone($timezone);
            if ($ts === null) {
                continue;
            }
            $day = $days[((int) $ts->format('N')) - 1];
            $hour = (int) $ts->format('G');
            $matrix[$day][$hour]++;
        }

        $flat = [];
        foreach ($matrix as $day => $hours) {
            foreach ($hours as $hour => $score) {
                if ($score > 0) {
                    $flat[] = ['day' => $day, 'hour' => $hour, 'score' => $score];
                }
            }
        }
        usort($flat, static fn (array $a, array $b): int => $b['score'] <=> $a['score']);

        return [
            'timezone' => $timezone,
            'sample_size' => $posts->count(),
            'top_slots' => array_slice($flat, 0, 5),
            'matrix' => $matrix,
        ];
    }

    /**
     * Classify short-form videos into the 2x2 Hook-vs-Hold Diagnostic Matrix (3s hook rate vs 15s hold rate).
     *
     * @param  list<array{id: string, title: string, hook_3s_rate: float, hold_15s_rate: float}>  $videos
     * @return list<array{id: string, title: string, hook_3s_rate: float, hold_15s_rate: float, quadrant: string, prescription: string}>
     */
    public function hookVsHoldMatrix(array $videos, float $hookThreshold = 0.65, float $holdThreshold = 0.35): array
    {
        $output = [];
        foreach ($videos as $video) {
            $hook = (float) ($video['hook_3s_rate'] ?? 0.0);
            $hold = (float) ($video['hold_15s_rate'] ?? 0.0);

            if ($hook >= $hookThreshold && $hold >= $holdThreshold) {
                $quadrant = 'winner';
                $prescription = 'Replicate this hook + pacing structure and repurpose into a carousel.';
            } elseif ($hook >= $hookThreshold && $hold < $holdThreshold) {
                $quadrant = 'strong_hook_weak_hold';
                $prescription = 'Strong opener but mid-video drop-off: tighten pacing between 4s–15s and add a pattern interrupt.';
            } elseif ($hook < $hookThreshold && $hold >= $holdThreshold) {
                $quadrant = 'weak_hook_strong_hold';
                $prescription = 'Great payoff hidden behind a slow intro: re-cut the first 3 seconds with a bold visual hook.';
            } else {
                $quadrant = 'rework';
                $prescription = 'Re-test both angle and format; consult Brand Profile and Trend Desk before reshooting.';
            }

            $output[] = [
                'id' => (string) ($video['id'] ?? ''),
                'title' => (string) ($video['title'] ?? 'Untitled video'),
                'hook_3s_rate' => round($hook, 3),
                'hold_15s_rate' => round($hold, 3),
                'quadrant' => $quadrant,
                'prescription' => $prescription,
            ];
        }

        return $output;
    }

    /**
     * Summarize the workspace's competitor watchlist benchmarks.
     *
     * @return array{count: int, avg_engagement_rate: float, avg_posts_per_week: float, competitors: list<array<string, mixed>>}
     */
    public function competitorBenchmarks(Workspace $workspace): array
    {
        $competitors = CompetitorAccount::query()
            ->where('workspace_id', $workspace->id)
            ->orderByDesc('engagement_rate')
            ->get();

        $count = $competitors->count();

        return [
            'count' => $count,
            'avg_engagement_rate' => $count > 0 ? round((float) $competitors->avg('engagement_rate'), 3) : 0.0,
            'avg_posts_per_week' => $count > 0 ? round((float) $competitors->avg('posts_per_week'), 2) : 0.0,
            'competitors' => $competitors->map(static fn (CompetitorAccount $c): array => [
                'id' => $c->id,
                'platform' => $c->platform,
                'handle' => $c->handle,
                'display_name' => $c->display_name,
                'followers_count' => $c->followers_count,
                'engagement_rate' => $c->engagement_rate,
                'posts_per_week' => $c->posts_per_week,
                'top_formats' => $c->top_formats ?? [],
            ])->all(),
        ];
    }
}
