<?php

declare(strict_types=1);

namespace App\Services\Ai;

use App\Exceptions\Ai\CircuitOpenException;
use Illuminate\Support\Facades\Cache;

/**
 * 5-error sliding-window circuit breaker per (provider, model).
 */
final class CircuitBreaker
{
    public const int FAILURE_THRESHOLD = 5;

    public const int WINDOW_SECONDS = 120;

    public const int COOLDOWN_SECONDS = 60;

    public function assertClosed(string $provider, string $model): void
    {
        if ($this->isOpen($provider, $model)) {
            throw new CircuitOpenException($provider, $model);
        }
    }

    public function isOpen(string $provider, string $model): bool
    {
        return Cache::has($this->openKey($provider, $model));
    }

    public function recordSuccess(string $provider, string $model): void
    {
        Cache::forget($this->failureKey($provider, $model));
        Cache::forget($this->openKey($provider, $model));
    }

    public function recordFailure(string $provider, string $model): int
    {
        $key = $this->failureKey($provider, $model);
        $count = ((int) Cache::get($key, 0)) + 1;
        Cache::put($key, $count, self::WINDOW_SECONDS);

        if ($count >= self::FAILURE_THRESHOLD) {
            Cache::put($this->openKey($provider, $model), true, self::COOLDOWN_SECONDS);
        }

        return $count;
    }

    private function failureKey(string $provider, string $model): string
    {
        return 'goodform:ai:cb:failures:'.hash('sha256', strtolower("{$provider}:{$model}"));
    }

    private function openKey(string $provider, string $model): string
    {
        return 'goodform:ai:cb:open:'.hash('sha256', strtolower("{$provider}:{$model}"));
    }
}
