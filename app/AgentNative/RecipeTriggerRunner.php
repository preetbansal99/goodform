<?php

declare(strict_types=1);

namespace App\AgentNative;

use App\Models\AgentRecipe;
use App\Models\User;
use App\Support\CausalEnvelope;
use App\Support\TraceSanitizer;

final class RecipeTriggerRunner
{
    public function __construct(
        private readonly AgentTeamDelegator $delegator,
    ) {}

    /**
     * Trigger a compiled AgentRecipe via AgentTeamDelegator with CausalEnvelope hop-depth enforcement.
     *
     * @param  array<string, mixed>  $eventPayload
     * @return array<string, mixed>
     */
    public function run(AgentRecipe $recipe, User $actor, array $eventPayload = []): array
    {
        $sanitizedPayload = TraceSanitizer::sanitizeArray($eventPayload);
        $envelope = CausalEnvelope::root(actorType: 'recipe');

        $delegation = $this->delegator->delegate(
            workspace: $recipe->workspace,
            actor: $actor,
            specialist: match ($recipe->specialist) {
                'copywriter' => 'draft_assistant',
                'analyst' => 'audience_analyst',
                'reviewer', 'strategist' => 'brain_strategist',
                default => $recipe->specialist,
            },
            goal: $recipe->natural_language_prompt,
            input: [
                'generate_content' => true,
                'recipe_id' => $recipe->id,
                'trigger_event' => $recipe->trigger_event,
                'action_plan' => $recipe->action_plan,
                'event_payload' => $sanitizedPayload,
                'causal_envelope' => $envelope->toArray(),
            ],
        );

        $recipe->forceFill(['last_triggered_at' => now()])->save();

        return [
            'recipe_id' => $recipe->id,
            'require_human_review' => true,
            'delegation' => $delegation,
        ];
    }
}
