<?php

declare(strict_types=1);

namespace App\AgentNative\Actions;

use App\AgentNative\ActionContext;
use App\AgentNative\ActionPrivacy;
use App\AgentNative\Contracts\AgentNativeAction;
use App\AgentNative\RecipeCompiler;
use App\Models\AgentRecipe;

final class CreateAgentRecipeAction implements AgentNativeAction
{
    public function __construct(
        private readonly RecipeCompiler $compiler,
    ) {}

    public function name(): string
    {
        return 'create-agent-recipe';
    }

    public function description(): string
    {
        return 'Compile a plain-English event-driven agent recipe that always routes drafts through human approval.';
    }

    public function httpMethod(): string
    {
        return 'POST';
    }

    public function ability(): string
    {
        return 'update';
    }

    public function privacy(): ActionPrivacy
    {
        return new ActionPrivacy(
            persistInChatHistory: true,
            persistInBrowser: true,
            requiresHumanReview: false,
        );
    }

    public function schema(): array
    {
        return [
            'type' => 'object',
            'required' => ['prompt'],
            'properties' => [
                'prompt' => ['type' => 'string', 'maxLength' => 1000],
                'name' => ['type' => 'string', 'maxLength' => 140],
            ],
            'additionalProperties' => false,
        ];
    }

    public function validationRules(): array
    {
        return [
            'prompt' => ['required', 'string', 'max:1000'],
            'name' => ['nullable', 'string', 'max:140'],
        ];
    }

    public function run(array $input, ActionContext $context): array
    {
        $compiled = $this->compiler->compile(
            prompt: (string) $input['prompt'],
            name: isset($input['name']) ? (string) $input['name'] : null,
        );

        $recipe = AgentRecipe::create([
            'workspace_id' => $context->workspace->id,
            'created_by' => $context->actor->id,
            'name' => $compiled['name'],
            'natural_language_prompt' => (string) $input['prompt'],
            'trigger_event' => $compiled['trigger_event'],
            'trigger_config' => $compiled['trigger_config'],
            'specialist' => $compiled['specialist'],
            'action_plan' => $compiled['action_plan'],
            'require_human_review' => true,
            'active' => true,
        ]);

        return $recipe->toArray();
    }
}
