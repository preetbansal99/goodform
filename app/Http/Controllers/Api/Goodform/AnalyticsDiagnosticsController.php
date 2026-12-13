<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\Goodform;

use App\Actions\Analytics\BuildAnalyticsDiagnostics;
use App\Http\Controllers\Api\Controller;
use App\Models\CompetitorAccount;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class AnalyticsDiagnosticsController extends Controller
{
    public function heatmap(Request $request, BuildAnalyticsDiagnostics $diagnostics): JsonResponse
    {
        $workspace = $request->user()->currentWorkspace;
        $this->authorize('view', $workspace);

        $validated = $request->validate([
            'timezone' => ['nullable', 'timezone'],
        ]);

        return response()->json([
            'data' => $diagnostics->bestTimeHeatmap(
                workspace: $workspace,
                timezone: (string) ($validated['timezone'] ?? 'UTC'),
            ),
        ]);
    }

    public function hookVsHold(Request $request, BuildAnalyticsDiagnostics $diagnostics): JsonResponse
    {
        $workspace = $request->user()->currentWorkspace;
        $this->authorize('view', $workspace);

        $validated = $request->validate([
            'videos' => ['required', 'array', 'min:1', 'max:50'],
            'videos.*.id' => ['required', 'string', 'max:120'],
            'videos.*.title' => ['required', 'string', 'max:200'],
            'videos.*.hook_3s_rate' => ['required', 'numeric', 'min:0', 'max:1'],
            'videos.*.hold_15s_rate' => ['required', 'numeric', 'min:0', 'max:1'],
        ]);

        return response()->json([
            'data' => $diagnostics->hookVsHoldMatrix($validated['videos']),
        ]);
    }

    public function competitors(Request $request, BuildAnalyticsDiagnostics $diagnostics): JsonResponse
    {
        $workspace = $request->user()->currentWorkspace;
        $this->authorize('view', $workspace);

        return response()->json([
            'data' => $diagnostics->competitorBenchmarks($workspace),
        ]);
    }

    public function storeCompetitor(Request $request): JsonResponse
    {
        $workspace = $request->user()->currentWorkspace;
        $this->authorize('update', $workspace);

        $validated = $request->validate([
            'platform' => ['required', 'string', 'max:32'],
            'handle' => ['required', 'string', 'max:191'],
            'display_name' => ['nullable', 'string', 'max:191'],
            'followers_count' => ['nullable', 'integer', 'min:0'],
            'engagement_rate' => ['nullable', 'numeric', 'min:0', 'max:100'],
            'posts_per_week' => ['nullable', 'numeric', 'min:0', 'max:100'],
            'top_formats' => ['nullable', 'array'],
        ]);

        $competitor = CompetitorAccount::updateOrCreate(
            [
                'workspace_id' => $workspace->id,
                'platform' => strtolower(trim($validated['platform'])),
                'handle' => ltrim(trim($validated['handle']), '@'),
            ],
            [
                'display_name' => $validated['display_name'] ?? null,
                'followers_count' => (int) ($validated['followers_count'] ?? 0),
                'engagement_rate' => (float) ($validated['engagement_rate'] ?? 0),
                'posts_per_week' => (float) ($validated['posts_per_week'] ?? 0),
                'top_formats' => $validated['top_formats'] ?? [],
                'last_synced_at' => now(),
            ],
        );

        return response()->json(['data' => $competitor], 201);
    }
}
