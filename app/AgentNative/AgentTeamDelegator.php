<?php

declare(strict_types=1);

namespace App\AgentNative;

use App\Actions\Agent\StartAgentRun;
use App\Models\AgentRun;
use App\Models\User;
use App\Models\Workspace;
use App\Support\CausalEnvelope;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

final class AgentTeamDelegator
{
    /**
     * @var array<string, array{
     *     key: string,
     *     description: string,
     *     allowed_capabilities: list<string>
     * }>
     */
    private const array SPECIALISTS = [
        'trend_researcher' => [
            'key' => 'trend_researcher',
            'description' => 'Monitors Public Trend Desk signals and format shifts while respecting source metric availability.',
            'allowed_capabilities' => [
                'search-trends',
                'get-brand-profile',
            ],
        ],
        'brain_strategist' => [
            'key' => 'brain_strategist',
            'description' => 'Synthesizes brand profile, prospective learning memory, and trends into evidence-backed angles.',
            'allowed_capabilities' => [
                'get-brand-profile',
                'search-trends',
                'get-learning-journal',
            ],
        ],
        'draft_assistant' => [
            'key' => 'draft_assistant',
            'description' => 'Drafts copy variations and prepares human review handoffs without ever self-approving posts.',
            'allowed_capabilities' => [
                'get-brand-profile',
                'request-human-review',
            ],
        ],
        'audience_analyst' => [
            'key' => 'audience_analyst',
            'description' => 'Evaluates workspace audience summaries and creator references to inform iteration.',
            'allowed_capabilities' => [
                'get-audience-insights',
                'get-learning-journal',
            ],
        ],
    ];

    /**
     * @return array<string, array{
     *     key: string,
     *     description: string,
     *     allowed_capabilities: list<string>
     * }>
     */
    public function specialists(): array
    {
        return self::SPECIALISTS;
    }

    /**
     * @param  array<string, mixed>  $input
     * @return array{replayed: bool, run: AgentRun}
     *
     * @throws ValidationException
     */
    public function delegate(
        Workspace $workspace,
        User $actor,
        string $specialist,
        string $goal,
        array $input = [],
        ?AgentRun $parentRun = null,
        ?string $idempotencyKey = null,
    ): array {
        if (! isset(self::SPECIALISTS[$specialist])) {
            throw ValidationException::withMessages([
                'specialist' => ["Unknown specialist '{$specialist}'."],
            ]);
        }

        if ($parentRun !== null && $parentRun->hop_depth >= CausalEnvelope::MAX_HOP_DEPTH) {
            throw ValidationException::withMessages([
                'parent_run_id' => [
                    sprintf('Delegation hop depth cannot exceed %d.', CausalEnvelope::MAX_HOP_DEPTH),
                ],
            ]);
        }

        $spec = self::SPECIALISTS[$specialist];
        $correlationId = $parentRun?->correlation_id ?? (string) Str::uuid7();
        $causationId = $parentRun?->id;
        $hopDepth = $parentRun !== null ? $parentRun->hop_depth + 1 : 0;

        return StartAgentRun::execute(
            $workspace,
            $actor,
            [
                'agent_type' => $specialist,
                'goal' => $goal,
                'input' => [
                    ...$input,
                    '_delegated_capabilities' => $spec['allowed_capabilities'],
                ],
                'correlation_id' => $correlationId,
                'causation_id' => $causationId,
                'hop_depth' => $hopDepth,
            ],
            $idempotencyKey,
        );
    }
}
