<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\Goodform;

use App\Actions\Analytics\BuildGoodformLearning;
use App\Actions\Analytics\SyncTryPostPublication;
use App\Actions\Goodform\RecordLearningExperiment;
use App\Http\Controllers\Api\Controller;
use App\Models\GoodformExperiment;
use App\Models\GoodformObservation;
use App\Support\Idempotency;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

class LearningController extends Controller
{
    public function index(Request $request, BuildGoodformLearning $learning): JsonResponse
    {
        $workspace = $request->user()->currentWorkspace;
        $this->authorize('view', $workspace);

        $validated = $request->validate([
            'prospective_only' => ['sometimes', 'boolean'],
            'limit' => ['sometimes', 'integer', 'min:1', 'max:50'],
        ]);

        $experiments = collect($learning->report($workspace));

        if ((bool) ($validated['prospective_only'] ?? false)) {
            $experiments = $experiments->filter(fn (array $item): bool => ! (bool) ($item['retrospective'] ?? false));
        }

        $limit = (int) ($validated['limit'] ?? 25);

        return response()->json([
            'data' => [
                'experiments' => $experiments->take($limit)->values()->all(),
                'total' => $experiments->count(),
                'factors' => GoodformExperiment::FACTORS,
                'metrics' => GoodformExperiment::METRICS,
                'windows' => GoodformObservation::WINDOWS,
            ],
        ]);
    }

    public function store(
        Request $request,
        BuildGoodformLearning $learning,
        SyncTryPostPublication $publication,
    ): JsonResponse {
        $workspace = $request->user()->currentWorkspace;
        $this->authorize('createPost', $workspace);

        $validated = $request->validate([
            'post_id' => ['required', 'uuid'],
            'review_revision' => ['required', 'integer', 'min:1'],
            'factor' => ['required', Rule::in(GoodformExperiment::FACTORS)],
            'hypothesis' => ['required', 'string', 'max:1500'],
            'metric' => ['required', Rule::in(array_keys(GoodformExperiment::METRICS))],
            'window_hours' => ['required', 'integer', Rule::in(GoodformObservation::WINDOWS)],
            'target_lift' => ['required', 'numeric', 'between:5,100'],
        ]);

        $actor = $request->user();
        $idempotencyKey = $request->header('Idempotency-Key') ?? $request->input('idempotency_key');

        $result = Idempotency::run(
            $workspace->id,
            'api:v1:goodform:learning:store',
            is_string($idempotencyKey) ? $idempotencyKey : null,
            $validated,
            function () use ($workspace, $actor, $validated, $learning, $publication): array {
                $experiment = RecordLearningExperiment::execute($workspace, $actor, $validated, $learning, $publication);

                return [
                    'id' => $experiment->id,
                    'post_id' => $experiment->post_id,
                    'review_revision' => $experiment->review_revision,
                    'content_hash' => $experiment->content_hash,
                    'format' => $experiment->format,
                    'title' => $experiment->title,
                    'factor' => $experiment->factor,
                    'hypothesis' => $experiment->hypothesis,
                    'metric' => $experiment->metric,
                    'window_hours' => $experiment->window_hours,
                    'target_lift' => $experiment->target_lift,
                    'retrospective' => (bool) $experiment->retrospective,
                    'baseline' => $experiment->baseline,
                ];
            },
        );

        return response()
            ->json(['data' => $result['payload']], $result['replayed'] ? 200 : 201)
            ->header('X-Idempotency-Replayed', $result['replayed'] ? 'true' : 'false');
    }
}
