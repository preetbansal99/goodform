<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\Goodform;

use App\Actions\Goodform\GoodformBrain;
use App\Actions\Goodform\PublicTrendDesk;
use App\Enums\BrainFormat;
use App\Http\Controllers\Api\Controller;
use App\Support\Idempotency;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

class BrainController extends Controller
{
    public function prepare(Request $request, PublicTrendDesk $desk): JsonResponse
    {
        $workspace = $request->user()->currentWorkspace;
        $this->authorize('view', $workspace);

        $formats = array_map(static fn (BrainFormat $format): string => $format->value, BrainFormat::cases());

        $validated = $request->validate([
            'format' => ['required', 'string', Rule::in($formats)],
            'niche' => ['required', 'string', 'max:200'],
            'voice' => ['required', 'string', 'max:200'],
            'goal' => ['required', 'string', 'max:300'],
            'brief' => ['required', 'string', 'max:2000'],
            'channel_id' => ['nullable', 'uuid'],
            'source_id' => ['nullable', 'uuid'],
            'include_visual' => ['sometimes', 'boolean'],
            'include_brand_profile' => ['sometimes', 'boolean'],
        ]);

        $actor = $request->user();
        $idempotencyKey = $request->header('Idempotency-Key') ?? $request->input('idempotency_key');

        $result = Idempotency::run(
            $workspace->id,
            'api:v1:goodform:brain:prepare',
            is_string($idempotencyKey) ? $idempotencyKey : null,
            $validated,
            function () use ($workspace, $actor, $validated, $desk): array {
                $run = GoodformBrain::prepare($workspace, $actor, $validated, $desk->freshEvidence());

                return [
                    'id' => $run->id,
                    'status' => $run->status->value,
                    'format' => $run->format->value,
                    'provider' => $run->provider,
                    'model' => $run->model,
                    'brief_hash' => $run->brief_hash,
                    'created_at' => $run->created_at?->toIso8601String(),
                ];
            },
        );

        return response()
            ->json(['data' => $result['payload']], $result['replayed'] ? 200 : 201)
            ->header('X-Idempotency-Replayed', $result['replayed'] ? 'true' : 'false');
    }
}
