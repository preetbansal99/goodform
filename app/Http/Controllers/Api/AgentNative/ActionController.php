<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\AgentNative;

use App\AgentNative\ActionContext;
use App\AgentNative\ActionRegistry;
use App\AgentNative\ApplicationStateStore;
use App\Http\Controllers\Api\Controller;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

final class ActionController extends Controller
{
    public function index(Request $request, ActionRegistry $registry): JsonResponse
    {
        $workspace = $request->user()->currentWorkspace;
        $this->authorize('view', $workspace);

        return response()->json([
            'data' => $registry->toCatalog(),
        ]);
    }

    public function invoke(
        Request $request,
        string $action,
        ActionRegistry $registry,
        ApplicationStateStore $stateStore,
    ): JsonResponse {
        $user = $request->user();
        $workspace = $user->currentWorkspace;
        $this->authorize('view', $workspace);

        $def = $registry->get($action);

        if ($def === null) {
            return response()->json([
                'message' => sprintf('Action [%s] not found.', $action),
            ], 404);
        }

        $arguments = $request->has('arguments')
            ? $request->input('arguments', [])
            : $request->except(['_token']);

        if (! is_array($arguments)) {
            $arguments = [];
        }

        $context = new ActionContext(
            workspace: $workspace,
            user: $user,
            surface: 'http',
            idempotencyKey: $request->header('Idempotency-Key'),
            applicationState: $stateStore->snapshot($workspace, $user),
        );

        $result = $registry->execute($action, $arguments, $context);
        $privacy = $def->privacy();

        return response()
            ->json([
                'data' => $result,
                'meta' => [
                    'action' => $action,
                    'privacy' => $privacy->toArray(),
                ],
            ])
            ->header('X-Agent-Native-Persist-Browser', $privacy->persistInBrowser ? 'true' : 'false')
            ->header('X-Agent-Native-Persist-History', $privacy->persistInChatHistory ? 'true' : 'false');
    }
}
