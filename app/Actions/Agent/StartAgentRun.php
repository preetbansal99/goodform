<?php

declare(strict_types=1);

namespace App\Actions\Agent;

use App\Actions\Goodform\BrandProfile;
use App\Enums\Agent\AgentRunStatus;
use App\Jobs\Agent\ExecuteAgentStepJob;
use App\Models\AgentRun;
use App\Models\User;
use App\Models\Workspace;
use App\Support\Idempotency;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

final class StartAgentRun
{
    public const int DEFAULT_MAX_STEPS = 8;

    public const int MAX_ALLOWED_STEPS = 20;

    public const int DEFAULT_TOKEN_BUDGET = 32000;

    public const int DEFAULT_COST_BUDGET_MICROS = 500000;

    /**
     * @param  array{
     *     agent_type: string,
     *     goal: string,
     *     input?: array<string, mixed>|null,
     *     max_steps?: int|null,
     *     token_budget?: int|null,
     *     cost_budget_micros?: int|null,
     *     correlation_id?: string|null,
     *     causation_id?: string|null,
     *     hop_depth?: int|null
     * }  $attributes
     * @return array{replayed: bool, run: AgentRun}
     */
    public static function execute(
        Workspace $workspace,
        User $actor,
        array $attributes,
        ?string $idempotencyKey = null,
    ): array {
        $result = Idempotency::run(
            $workspace->id,
            'agent-runs:start',
            $idempotencyKey,
            [
                'agent_type' => $attributes['agent_type'],
                'goal' => $attributes['goal'],
                'input' => $attributes['input'] ?? [],
                'max_steps' => (int) ($attributes['max_steps'] ?? self::DEFAULT_MAX_STEPS),
                'token_budget' => (int) ($attributes['token_budget'] ?? self::DEFAULT_TOKEN_BUDGET),
                'cost_budget_micros' => (int) ($attributes['cost_budget_micros'] ?? self::DEFAULT_COST_BUDGET_MICROS),
            ],
            function () use ($workspace, $actor, $attributes, $idempotencyKey): array {
                $brand = BrandProfile::read($workspace);

                $run = DB::transaction(function () use ($workspace, $actor, $attributes, $idempotencyKey, $brand): AgentRun {
                    $run = AgentRun::query()->create([
                        'workspace_id' => $workspace->id,
                        'user_id' => $actor->id,
                        'agent_type' => $attributes['agent_type'],
                        'status' => AgentRunStatus::Queued,
                        'goal' => $attributes['goal'],
                        'input' => $attributes['input'] ?? [],
                        'brand_profile_hash' => $brand['hash'],
                        'max_steps' => max(1, min(self::MAX_ALLOWED_STEPS, (int) ($attributes['max_steps'] ?? self::DEFAULT_MAX_STEPS))),
                        'token_budget' => max(1000, (int) ($attributes['token_budget'] ?? self::DEFAULT_TOKEN_BUDGET)),
                        'cost_budget_micros' => max(1000, (int) ($attributes['cost_budget_micros'] ?? self::DEFAULT_COST_BUDGET_MICROS)),
                        'correlation_id' => $attributes['correlation_id'] ?? (string) Str::uuid7(),
                        'causation_id' => $attributes['causation_id'] ?? null,
                        'hop_depth' => min(2, max(0, (int) ($attributes['hop_depth'] ?? 0))),
                        'idempotency_key' => filled($idempotencyKey) ? trim($idempotencyKey) : null,
                        'last_heartbeat_at' => now(),
                    ]);

                    $run->appendEvent('run.queued', [
                        'status' => AgentRunStatus::Queued->value,
                        'agent_type' => $run->agent_type,
                        'summary' => 'Agent run queued for execution.',
                    ]);

                    return $run;
                });

                ExecuteAgentStepJob::dispatch($run->id, 1)->afterCommit();

                return ['run_id' => $run->id];
            },
        );

        return [
            'replayed' => $result['replayed'],
            'run' => AgentRun::query()->findOrFail($result['payload']['run_id']),
        ];
    }
}
