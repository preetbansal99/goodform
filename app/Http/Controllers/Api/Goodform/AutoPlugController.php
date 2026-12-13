<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\Goodform;

use App\Actions\Goodform\EvaluateAutoPlugs;
use App\Http\Controllers\Api\Controller;
use App\Models\Post;
use App\Models\PostAutoPlug;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class AutoPlugController extends Controller
{
    public function index(Request $request, Post $post): JsonResponse
    {
        $workspace = $request->user()->currentWorkspace;
        $this->authorize('view', $workspace);
        abort_unless($post->workspace_id === $workspace->id, 404);

        return response()->json([
            'data' => PostAutoPlug::query()
                ->where('workspace_id', $workspace->id)
                ->where('post_id', $post->id)
                ->orderBy('created_at')
                ->get(),
        ]);
    }

    public function store(Request $request, Post $post, EvaluateAutoPlugs $evaluator): JsonResponse
    {
        $workspace = $request->user()->currentWorkspace;
        $this->authorize('update', $workspace);
        abort_unless($post->workspace_id === $workspace->id, 404);

        $validated = $request->validate([
            'trigger_type' => ['required', 'in:delay,milestone'],
            'delay_minutes' => ['nullable', 'integer', 'min:0', 'max:1440'],
            'metric' => ['nullable', 'in:likes,replies,reposts,views'],
            'threshold' => ['nullable', 'integer', 'min:1'],
            'body' => ['required', 'string', 'max:1000'],
        ]);

        $plug = PostAutoPlug::create([
            'workspace_id' => $workspace->id,
            'post_id' => $post->id,
            'trigger_type' => $validated['trigger_type'],
            'delay_minutes' => $validated['delay_minutes'] ?? null,
            'metric' => $validated['metric'] ?? null,
            'threshold' => $validated['threshold'] ?? null,
            'body' => trim($validated['body']),
            'enabled' => true,
            'status' => 'pending',
        ]);

        return response()->json([
            'data' => $plug,
            'x_url_warning' => $evaluator->inspectXUrlCostWarning(
                (string) ($post->platform?->value ?? ''),
                (string) $post->content,
            ),
        ], 201);
    }

    public function evaluate(Request $request, Post $post, EvaluateAutoPlugs $evaluator): JsonResponse
    {
        $workspace = $request->user()->currentWorkspace;
        $this->authorize('view', $workspace);
        abort_unless($post->workspace_id === $workspace->id, 404);

        $validated = $request->validate([
            'metrics' => ['nullable', 'array'],
        ]);

        return response()->json([
            'data' => $evaluator->evaluate($post, (array) ($validated['metrics'] ?? [])),
            'x_url_warning' => $evaluator->inspectXUrlCostWarning(
                (string) ($post->platform?->value ?? ''),
                (string) $post->content,
            ),
        ]);
    }
}
