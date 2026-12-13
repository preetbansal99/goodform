<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\AgentNative;

use App\AgentNative\AgentTeamDelegator;
use App\Http\Controllers\Api\Controller;
use App\Models\AgentRun;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;
use Symfony\Component\HttpFoundation\Response;

final class TeamDelegationController extends Controller
{
    public function specialists(Request $request, AgentTeamDelegator $delegator): JsonResponse
    {
        $workspace = $request->user()->currentWorkspace;
        $this->authorize('view', $workspace);

        return response()->json([
            'data' => array_values($delegator->specialists()),
        ]);
    }

    public function delegate(Request $request, AgentTeamDelegator $delegator): JsonResponse
    {
        $user = $request->user();
        $workspace = $user->currentWorkspace;
        $this->authorize('view', $workspace);

        $validated = $request->validate([
            'specialist' => ['required', 'string', Rule::in(array_keys($delegator->specialists()))],
            'goal' => ['required', 'string', 'max:2000'],
            'input' => ['sometimes', 'array'],
            'parent_run_id' => ['nullable', 'uuid'],
        ]);

        $parentRun = null;
        if (filled($validated['parent_run_id'] ?? null)) {
            $parentRun = AgentRun::query()
                ->where('workspace_id', $workspace->id)
                ->findOrFail($validated['parent_run_id']);
        }

        $idempotencyKey = $request->header('Idempotency-Key') ?? $request->input('idempotency_key');

        $result = $delegator->delegate(
            workspace: $workspace,
            actor: $user,
            specialist: (string) $validated['specialist'],
            goal: (string) $validated['goal'],
            input: $validated['input'] ?? [],
            parentRun: $parentRun,
            idempotencyKey: is_string($idempotencyKey) && $idempotencyKey !== '' ? $idempotencyKey : null,
        );

        $run = $result['run'];

        return response()
            ->json([
                'data' => [
                    'id' => $run->id,
                    'agent_type' => $run->agent_type,
                    'status' => $run->status->value,
                    'goal' => $run->goal,
                    'correlation_id' => $run->correlation_id,
                    'causation_id' => $run->causation_id,
                    'hop_depth' => $run->hop_depth,
                ],
                'replayed' => $result['replayed'],
            ], $result['replayed'] ? Response::HTTP_OK : Response::HTTP_ACCEPTED)
            ->header('X-Idempotency-Replayed', $result['replayed'] ? 'true' : 'false');
    }
}
