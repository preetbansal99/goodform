<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\AgentNative;

use App\AgentNative\ApplicationStateStore;
use App\Http\Controllers\Api\Controller;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class ApplicationStateController extends Controller
{
    public function __construct(
        private readonly ApplicationStateStore $store,
    ) {}

    public function index(Request $request): JsonResponse
    {
        $user = $request->user();
        $workspace = $user->currentWorkspace;

        $this->authorize('view', $workspace);

        return response()->json([
            'state' => $this->store->snapshot($workspace, $user),
        ]);
    }

    public function update(Request $request, string $key): JsonResponse
    {
        $user = $request->user();
        $workspace = $user->currentWorkspace;

        $this->authorize('view', $workspace);

        $validated = $request->validate([
            'value' => ['required', 'array'],
            'surface' => ['sometimes', 'string', 'max:16'],
        ]);

        $state = $this->store->put(
            $workspace,
            $user,
            $key,
            $validated['value'],
            $validated['surface'] ?? 'ui',
        );

        return response()->json([
            'key' => $state->key,
            'value' => $state->value,
            'version' => $state->version,
            'updated_by_surface' => $state->updated_by_surface,
            'updated_at' => $state->updated_at?->toIso8601String(),
        ]);
    }

    public function destroy(Request $request, string $key): JsonResponse
    {
        $user = $request->user();
        $workspace = $user->currentWorkspace;

        $this->authorize('view', $workspace);

        $this->store->forget($workspace, $user, $key);

        return response()->json(status: 204);
    }
}
