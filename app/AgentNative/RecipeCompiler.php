<?php

declare(strict_types=1);

namespace App\AgentNative;

use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

final class RecipeCompiler
{
    /** @var list<string> */
    private const array FORBIDDEN_DIRECTIVES = [
        'auto_publish',
        'auto-publish',
        'bypass approval',
        'skip approval',
        'self-approve',
        'self_approve',
        'publish without approval',
    ];

    /**
     * Compile a plain-English automation instruction into a safe, human-gated AgentRecipe definition.
     *
     * @return array{
     *   name: string,
     *   trigger_event: string,
     *   trigger_config: array<string, mixed>,
     *   specialist: string,
     *   action_plan: list<string>,
     *   require_human_review: true
     * }
     */
    public function compile(string $prompt, ?string $name = null): array
    {
        $clean = trim($prompt);
        if ($clean === '') {
            throw ValidationException::withMessages(['prompt' => 'Recipe prompt cannot be empty.']);
        }

        $lower = Str::lower($clean);
        foreach (self::FORBIDDEN_DIRECTIVES as $forbidden) {
            if (Str::contains($lower, $forbidden)) {
                throw ValidationException::withMessages([
                    'prompt' => 'Goodform recipes cannot auto-publish or bypass human approval. Drafts must always route through request-human-review.',
                ]);
            }
        }

        $triggerEvent = match (true) {
            Str::contains($lower, ['weekly', 'every monday', 'every week']) => 'schedule_weekly',
            Str::contains($lower, ['rss', 'blog', 'youtube', 'article', 'feed']) => 'rss_new_item',
            Str::contains($lower, ['trend', 'viral', 'spike']) => 'trend_spike',
            Str::contains($lower, ['likes', 'views', 'milestone', 'viral']) => 'post_milestone',
            Str::contains($lower, ['schedule']) => 'schedule_weekly',
            default => 'manual',
        };

        $specialist = match (true) {
            Str::contains($lower, ['carousel', 'thread', 'draft', 'write', 'copy']) => 'draft_assistant',
            Str::contains($lower, ['heatmap', 'analytics', 'competitor', 'metric', 'audience analysis']) => 'audience_analyst',
            Str::contains($lower, ['trend', 'viral']) => 'trend_researcher',
            default => 'brain_strategist',
        };

        $actionPlan = ['get-brand-profile'];
        if ($triggerEvent === 'trend_spike') {
            $actionPlan[] = 'search-trends';
        }
        if (Str::contains($lower, ['carousel', 'slides', 'pdf'])) {
            $actionPlan[] = 'generate-carousel-deck';
        }
        if (Str::contains($lower, ['heatmap', 'best time'])) {
            $actionPlan[] = 'get-best-time-heatmap';
        }
        $actionPlan[] = 'request-human-review';

        return [
            'name' => $name && trim($name) !== '' ? trim($name) : Str::limit($clean, 80),
            'trigger_event' => $triggerEvent,
            'trigger_config' => ['source_prompt' => $clean],
            'specialist' => $specialist,
            'action_plan' => array_values(array_unique($actionPlan)),
            'require_human_review' => true,
        ];
    }
}
