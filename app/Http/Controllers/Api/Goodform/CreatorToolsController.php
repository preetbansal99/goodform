<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\Goodform;

use App\Actions\Goodform\CalculatePostingStreak;
use App\Actions\Goodform\ImportBulkCsvPosts;
use App\Actions\Goodform\LearnFromEditDiff;
use App\Http\Controllers\Api\Controller;
use App\Models\Idea;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class CreatorToolsController extends Controller
{
    public function streak(Request $request, CalculatePostingStreak $calculator): JsonResponse
    {
        $workspace = $request->user()->currentWorkspace;
        $this->authorize('view', $workspace);

        $validated = $request->validate([
            'timezone' => ['nullable', 'timezone'],
        ]);

        return response()->json([
            'data' => $calculator->handle($workspace, (string) ($validated['timezone'] ?? 'UTC')),
        ]);
    }

    public function importCsv(Request $request, ImportBulkCsvPosts $importer): JsonResponse
    {
        $workspace = $request->user()->currentWorkspace;
        $this->authorize('update', $workspace);

        $validated = $request->validate([
            'csv' => ['required', 'string', 'max:500000'],
            'default_status' => ['nullable', 'in:draft,pending_approval'],
        ]);

        return response()->json([
            'data' => $importer->handle(
                workspace: $workspace,
                actor: $request->user(),
                csvContent: $validated['csv'],
                defaultStatus: (string) ($validated['default_status'] ?? 'draft'),
            ),
        ], 201);
    }

    public function quickCapture(Request $request): JsonResponse
    {
        $workspace = $request->user()->currentWorkspace;
        $this->authorize('update', $workspace);

        $validated = $request->validate([
            'title' => ['required', 'string', 'max:200'],
            'body' => ['nullable', 'string', 'max:10000'],
            'source_url' => ['nullable', 'url', 'max:500'],
        ]);

        $body = trim((string) ($validated['body'] ?? ''));
        if (! empty($validated['source_url'])) {
            $body = trim($body."\n\nSource: ".$validated['source_url']);
        }

        $idea = Idea::create([
            'workspace_id' => $workspace->id,
            'user_id' => $request->user()->id,
            'title' => trim($validated['title']),
            'body' => $body !== '' ? $body : null,
            'position' => 0,
        ]);

        return response()->json(['data' => $idea], 201);
    }

    public function learnFromDiff(Request $request, LearnFromEditDiff $learner): JsonResponse
    {
        $workspace = $request->user()->currentWorkspace;
        $this->authorize('view', $workspace);

        $validated = $request->validate([
            'ai_draft' => ['required', 'string', 'max:10000'],
            'human_final' => ['required', 'string', 'max:10000'],
        ]);

        return response()->json([
            'data' => $learner->analyze($validated['ai_draft'], $validated['human_final']),
        ]);
    }
}
