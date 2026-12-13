<?php

declare(strict_types=1);

namespace App\Services\Ai;

use Closure;
use Illuminate\Support\Facades\Cache;
use RuntimeException;

/**
 * Two-phase Reserve-and-Reconcile workspace AI budget guard.
 * Reserves estimated cost micros before calling a model and always reconciles
 * actual spend (or releases the reservation on failure) inside `finally`.
 */
final class BudgetGuard
{
    public const array LEGACY_SOURCE_FEATURES = [
        'goodform_strategist',
        'idea_generator',
        'media_alt_text_generator',
        'post_content_shortener',
        'post_writing_assistant',
    ];

    public const int DAILY_TTL_SECONDS = 90000;

    /**
     * @template T
     *
     * @param  Closure(): array{result: T, actual_cost_micros: int}  $operation
     * @return array{result: T, spent_micros: int, remaining_micros: int}
     */
    public function guard(
        string $workspaceId,
        string $sourceFeature,
        int $estimatedCostMicros,
        int $dailyLimitMicros,
        Closure $operation,
    ): array {
        $reserved = max(0, $estimatedCostMicros);
        $lockKey = "goodform:ai:budget:lock:{$workspaceId}";
        $usageKey = $this->usageKey($workspaceId);

        Cache::lock($lockKey, 15)->block(5, function () use ($usageKey, $reserved, $dailyLimitMicros, $sourceFeature): void {
            $spent = (int) Cache::get($usageKey, 0);
            if ($spent + $reserved > $dailyLimitMicros) {
                throw new RuntimeException("Workspace AI daily budget exceeded for feature [{$sourceFeature}].");
            }
            Cache::put($usageKey, $spent + $reserved, self::DAILY_TTL_SECONDS);
        });

        $actualCost = null;

        try {
            $outcome = $operation();
            $actualCost = max(0, (int) ($outcome['actual_cost_micros'] ?? 0));

            return [
                'result' => $outcome['result'],
                'spent_micros' => $actualCost,
                'remaining_micros' => max(0, $dailyLimitMicros - $this->currentSpend($workspaceId) + ($reserved - $actualCost)),
            ];
        } finally {
            $delta = ($actualCost ?? 0) - $reserved;
            if ($delta !== 0) {
                Cache::lock($lockKey, 15)->block(5, function () use ($usageKey, $delta): void {
                    $current = (int) Cache::get($usageKey, 0);
                    Cache::put($usageKey, max(0, $current + $delta), self::DAILY_TTL_SECONDS);
                });
            }
        }
    }

    public function currentSpend(string $workspaceId): int
    {
        return (int) Cache::get($this->usageKey($workspaceId), 0);
    }

    private function usageKey(string $workspaceId): string
    {
        return sprintf('goodform:ai:budget:spend:%s:%s', $workspaceId, now()->utc()->format('Y-m-d'));
    }
}
