<?php

declare(strict_types=1);

namespace App\Services\Ai;

use Closure;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * Unified AI execution gateway enforcing:
 * - Fail-fast capability verification (CapabilityRequirement vs ModelCapabilities)
 * - Explicit fallback policy (FallbackPolicy::None default; never silently falls back to ChatGptPlan)
 * - Structured logging of requested_provider vs resolved_provider + source_feature
 * - Per-provider CircuitBreaker and Reserve-and-Reconcile BudgetGuard
 */
final class ModelGateway
{
    public const string FALLBACK_NONE = 'none';

    public function __construct(
        private readonly CircuitBreaker $circuitBreaker,
        private readonly BudgetGuard $budgetGuard,
    ) {}

    /**
     * Resolve and validate a target provider/model without silent fallback.
     *
     * @return array{requested_provider: string, resolved_provider: string, model: string, capabilities: ModelCapabilities}
     */
    public function resolve(
        string $requestedProvider,
        string $model,
        CapabilityRequirement $requirement,
        string $fallbackPolicy = self::FALLBACK_NONE,
    ): array {
        $capabilities = ModelCapabilities::for($requestedProvider, $model);
        $capabilities->assertSatisfies($requirement);

        return [
            'requested_provider' => $requestedProvider,
            'resolved_provider' => $requestedProvider,
            'model' => $model,
            'capabilities' => $capabilities,
        ];
    }

    /**
     * Execute an AI operation through capability checks, circuit breaker, and budget guard.
     *
     * @template T
     *
     * @param  Closure(): array{result: T, actual_cost_micros: int}  $operation
     * @return array{result: T, requested_provider: string, resolved_provider: string, model: string, spent_micros: int}
     */
    public function execute(
        string $workspaceId,
        string $sourceFeature,
        string $requestedProvider,
        string $model,
        CapabilityRequirement $requirement,
        int $estimatedCostMicros,
        int $dailyLimitMicros,
        Closure $operation,
        string $fallbackPolicy = self::FALLBACK_NONE,
    ): array {
        $target = $this->resolve($requestedProvider, $model, $requirement, $fallbackPolicy);
        $this->circuitBreaker->assertClosed($target['resolved_provider'], $target['model']);

        Log::info('Goodform ModelGateway dispatch.', [
            'workspace_id' => $workspaceId,
            'source_feature' => $sourceFeature,
            'requested_provider' => $target['requested_provider'],
            'resolved_provider' => $target['resolved_provider'],
            'model' => $target['model'],
            'fallback_policy' => $fallbackPolicy,
        ]);

        try {
            $guarded = $this->budgetGuard->guard(
                $workspaceId,
                $sourceFeature,
                $estimatedCostMicros,
                $dailyLimitMicros,
                $operation,
            );
            $this->circuitBreaker->recordSuccess($target['resolved_provider'], $target['model']);

            return [
                'result' => $guarded['result'],
                'requested_provider' => $target['requested_provider'],
                'resolved_provider' => $target['resolved_provider'],
                'model' => $target['model'],
                'spent_micros' => $guarded['spent_micros'],
            ];
        } catch (Throwable $exception) {
            $this->circuitBreaker->recordFailure($target['resolved_provider'], $target['model']);

            throw $exception;
        }
    }
}
