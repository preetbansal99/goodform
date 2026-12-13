<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\Goodform;

use App\Actions\Analytics\BuildAnalyticsDiagnostics;
use App\Actions\Analytics\EvaluateLearningCohort;
use App\Http\Controllers\Api\Controller;
use App\Models\Post;
use App\Models\ShareableReport;
use App\Support\UtmTagger;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Str;

class ShareableReportController extends Controller
{
    public function store(Request $request): JsonResponse
    {
        $workspace = $request->user()->currentWorkspace;
        $this->authorize('update', $workspace);

        $validated = $request->validate([
            'title' => ['required', 'string', 'max:160'],
            'white_label' => ['nullable', 'boolean'],
            'ttl_days' => ['nullable', 'integer', 'min:1', 'max:365'],
            'config' => ['nullable', 'array'],
        ]);

        $plainToken = Str::random(40);
        $report = ShareableReport::create([
            'workspace_id' => $workspace->id,
            'created_by' => $request->user()->id,
            'title' => trim($validated['title']),
            'token_hash' => hash('sha256', $plainToken),
            'config' => $validated['config'] ?? [],
            'white_label' => (bool) ($validated['white_label'] ?? false),
            'expires_at' => isset($validated['ttl_days']) ? now()->addDays((int) $validated['ttl_days']) : null,
        ]);

        return response()->json([
            'data' => [
                'id' => $report->id,
                'title' => $report->title,
                'public_token' => $plainToken,
                'public_url' => url("/api/v1/goodform/reports/public/{$plainToken}"),
                'white_label' => $report->white_label,
                'expires_at' => $report->expires_at?->toIso8601String(),
            ],
        ], 201);
    }

    public function showPublic(string $token, BuildAnalyticsDiagnostics $diagnostics): JsonResponse
    {
        $report = ShareableReport::query()
            ->where('token_hash', hash('sha256', $token))
            ->first();

        if ($report === null || ! $report->isAccessible()) {
            abort(404, 'Shareable report not found or expired.');
        }

        $report->increment('view_count');
        $workspace = $report->workspace;

        return response()->json([
            'data' => [
                'title' => $report->title,
                'white_label' => $report->white_label,
                'view_count' => $report->view_count,
                'published_posts_count' => Post::query()
                    ->where('workspace_id', $workspace->id)
                    ->whereNotNull('published_at')
                    ->count(),
                'heatmap' => $diagnostics->bestTimeHeatmap($workspace),
                'competitors' => $diagnostics->competitorBenchmarks($workspace),
            ],
        ]);
    }

    public function tagUtm(Request $request): JsonResponse
    {
        $workspace = $request->user()->currentWorkspace;
        $this->authorize('view', $workspace);

        $validated = $request->validate([
            'content' => ['required', 'string', 'max:10000'],
            'platform' => ['required', 'string', 'max:32'],
            'campaign' => ['required', 'string', 'max:120'],
            'content_tag' => ['nullable', 'string', 'max:120'],
            'medium' => ['nullable', 'string', 'max:64'],
        ]);

        return response()->json([
            'data' => [
                'tagged_content' => UtmTagger::tagContent(
                    content: $validated['content'],
                    platform: $validated['platform'],
                    campaign: $validated['campaign'],
                    contentTag: $validated['content_tag'] ?? null,
                    medium: (string) ($validated['medium'] ?? 'social'),
                ),
            ],
        ]);
    }

    public function evaluateCohort(Request $request, EvaluateLearningCohort $evaluator): JsonResponse
    {
        $workspace = $request->user()->currentWorkspace;
        $this->authorize('view', $workspace);

        $validated = $request->validate([
            'baseline_values' => ['required', 'array', 'min:1'],
            'baseline_values.*' => ['numeric'],
            'cohort_values' => ['required', 'array', 'min:1'],
            'cohort_values.*' => ['numeric'],
            'target_lift_percent' => ['nullable', 'numeric', 'min:1', 'max:500'],
        ]);

        return response()->json([
            'data' => $evaluator->evaluate(
                baselineValues: $validated['baseline_values'],
                cohortValues: $validated['cohort_values'],
                targetLiftPercent: (float) ($validated['target_lift_percent'] ?? 15.0),
            ),
        ]);
    }
}
