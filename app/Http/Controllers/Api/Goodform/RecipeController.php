<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\Goodform;

use App\AgentNative\RecipeCompiler;
use App\AgentNative\RecipeTriggerRunner;
use App\Http\Controllers\Api\Controller;
use App\Models\AgentRecipe;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class RecipeController extends Controller
{
    public function index(Request $request): JsonResponse
    {
        $workspace = $request->user()->currentWorkspace;
        $this->authorize('view', $workspace);

        return response()->json([
            'data' => AgentRecipe::query()
                ->where('workspace_id', $workspace->id)
                ->latest()
                ->get(),
        ]);
    }

    public function store(Request $request, RecipeCompiler $compiler): JsonResponse
    {
        $workspace = $request->user()->currentWorkspace;
        $this->authorize('update', $workspace);

        $validated = $request->validate([
            'prompt' => ['required', 'string', 'max:1000'],
            'name' => ['nullable', 'string', 'max:140'],
            'frequency' => ['sometimes', 'in:manual,schedule_daily,schedule_weekly'],
        ]);

        $compiled = $compiler->compile(
            prompt: $validated['prompt'],
            name: $validated['name'] ?? null,
        );

        $recipe = AgentRecipe::create([
            'workspace_id' => $workspace->id,
            'created_by' => $request->user()->id,
            'name' => $compiled['name'],
            'natural_language_prompt' => $validated['prompt'],
            'trigger_event' => $validated['frequency'] ?? $compiled['trigger_event'],
            'trigger_config' => $compiled['trigger_config'],
            'specialist' => $compiled['specialist'],
            'action_plan' => $compiled['action_plan'],
            'require_human_review' => true,
            'active' => true,
        ]);

        return response()->json(['data' => $recipe], 201);
    }

    public function trigger(Request $request, AgentRecipe $recipe, RecipeTriggerRunner $runner): JsonResponse
    {
        $workspace = $request->user()->currentWorkspace;
        $this->authorize('update', $workspace);
        abort_unless($recipe->workspace_id === $workspace->id, 404);
        abort_unless($recipe->active, 409, 'Resume this recipe before running it.');

        $validated = $request->validate([
            'event_payload' => ['nullable', 'array'],
        ]);

        return response()->json([
            'data' => $runner->run(
                recipe: $recipe,
                actor: $request->user(),
                eventPayload: (array) ($validated['event_payload'] ?? []),
            ),
        ]);
    }
}
