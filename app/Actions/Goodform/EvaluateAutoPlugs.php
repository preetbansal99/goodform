<?php

declare(strict_types=1);

namespace App\Actions\Goodform;

use App\Models\Post;
use App\Models\PostAutoPlug;
use Carbon\CarbonInterface;

final class EvaluateAutoPlugs
{
    public const float X_EXTERNAL_LINK_COST_USD = 0.200;

    /**
     * Evaluate pending auto-plugs for a published post against elapsed time or live engagement metrics.
     *
     * @param  array<string, int|float>  $metrics  e.g. ['likes' => 120, 'replies' => 14, 'reposts' => 8, 'views' => 4500]
     * @return list<array{id: string, should_trigger: bool, reason: string, body: string}>
     */
    public function evaluate(Post $post, array $metrics = [], ?CarbonInterface $now = null): array
    {
        $now ??= now();
        $results = [];

        $plugs = PostAutoPlug::query()
            ->where('workspace_id', $post->workspace_id)
            ->where('post_id', $post->id)
            ->where('enabled', true)
            ->where('status', 'pending')
            ->get();

        foreach ($plugs as $plug) {
            if ($plug->trigger_type === 'delay') {
                $publishedAt = $post->published_at;
                $delay = max(0, (int) ($plug->delay_minutes ?? 0));
                $ready = $publishedAt !== null && $publishedAt->copy()->addMinutes($delay)->lte($now);

                $results[] = [
                    'id' => $plug->id,
                    'should_trigger' => $ready,
                    'reason' => $ready
                        ? "Elapsed {$delay}m since publication."
                        : 'Waiting for scheduled delay window.',
                    'body' => $plug->body,
                ];

                continue;
            }

            $metricName = (string) ($plug->metric ?? 'likes');
            $threshold = max(1, (int) ($plug->threshold ?? 1));
            $current = (int) ($metrics[$metricName] ?? 0);
            $ready = $current >= $threshold;

            $results[] = [
                'id' => $plug->id,
                'should_trigger' => $ready,
                'reason' => $ready
                    ? "Milestone reached: {$metricName} ({$current}) >= {$threshold}."
                    : "Milestone pending: {$metricName} ({$current}) < {$threshold}.",
                'body' => $plug->body,
            ];
        }

        return $results;
    }

    /**
     * Detect X/Twitter external URL in main post body and recommend moving it to a first comment / auto-plug.
     *
     * @return array{has_warning: bool, estimated_api_surcharge_usd: float, recommendation: ?string}
     */
    public function inspectXUrlCostWarning(string $platform, string $content): array
    {
        $isX = in_array(strtolower($platform), ['x', 'twitter'], true);
        $hasUrl = (bool) preg_match('#https?://[^\s]+#i', $content);

        if (! $isX || ! $hasUrl) {
            return [
                'has_warning' => false,
                'estimated_api_surcharge_usd' => 0.0,
                'recommendation' => null,
            ];
        }

        return [
            'has_warning' => true,
            'estimated_api_surcharge_usd' => self::X_EXTERNAL_LINK_COST_USD,
            'recommendation' => 'Move the external link into a scheduled first comment or milestone auto-plug to avoid X link-in-body reach throttling and $0.200/post link surcharge.',
        ];
    }
}
