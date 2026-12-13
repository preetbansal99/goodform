<?php

declare(strict_types=1);

namespace App\Http\Controllers\App;

use App\Actions\Analytics\BuildAnalyticsDiagnostics;
use App\Actions\Post\Approval\RecordExternalGuestApproval;
use App\Http\Controllers\Controller;
use App\Models\OAuthReauthToken;
use App\Models\Post;
use App\Models\ShareableReport;
use Illuminate\Http\Request;
use Illuminate\Validation\ValidationException;
use Inertia\Inertia;
use Inertia\Response;

class GoodformPublicController extends Controller
{
    public function review(Request $request, string $token, RecordExternalGuestApproval $recorder): Response
    {
        $batchParam = trim((string) $request->query('batch', ''));
        $tokens = $batchParam !== ''
            ? array_values(array_unique(array_filter(array_map('trim', explode(',', $token.','.$batchParam)))))
            : [$token];

        if (count($tokens) > 1) {
            $items = [];
            foreach ($tokens as $itemToken) {
                try {
                    $items[] = [
                        'token' => $itemToken,
                        'review' => $recorder->inspect($itemToken),
                        'error' => null,
                    ];
                } catch (ValidationException $e) {
                    $items[] = [
                        'token' => $itemToken,
                        'review' => null,
                        'error' => $e->getMessage(),
                    ];
                }
            }

            return Inertia::render('goodform/PublicReview', [
                'token' => $token,
                'review' => $items[0]['review'] ?? null,
                'batch' => $items,
                'batchTitle' => trim((string) $request->query('title', 'Campaign Batch Review')),
                'error' => null,
            ]);
        }

        try {
            $payload = $recorder->inspect($token);
            $error = null;
        } catch (ValidationException $e) {
            $payload = null;
            $error = $e->getMessage();
        }

        return Inertia::render('goodform/PublicReview', [
            'token' => $token,
            'review' => $payload,
            'batch' => null,
            'batchTitle' => null,
            'error' => $error,
        ]);
    }

    public function report(string $token, BuildAnalyticsDiagnostics $diagnostics): Response
    {
        $report = ShareableReport::query()
            ->where('token_hash', hash('sha256', $token))
            ->first();

        if ($report === null || ! $report->isAccessible()) {
            return Inertia::render('goodform/PublicReport', [
                'report' => null,
                'error' => 'This report link is invalid or has expired.',
            ]);
        }

        $report->increment('view_count');
        $workspace = $report->workspace;

        return Inertia::render('goodform/PublicReport', [
            'report' => [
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
            'error' => null,
        ]);
    }

    public function reauth(string $token): Response
    {
        $record = OAuthReauthToken::query()
            ->with('socialAccount')
            ->where('token_hash', hash('sha256', $token))
            ->first();

        if ($record === null || ! $record->isUsable()) {
            return Inertia::render('goodform/PublicReauth', [
                'reauth' => null,
                'error' => 'This reconnect link is invalid or has expired.',
            ]);
        }

        return Inertia::render('goodform/PublicReauth', [
            'reauth' => [
                'platform' => (string) ($record->socialAccount?->platform?->value ?? 'social'),
                'username' => $record->socialAccount?->username,
                'expires_at' => $record->expires_at->toIso8601String(),
                'token' => $token,
            ],
            'error' => null,
        ]);
    }
}
