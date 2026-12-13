<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\Goodform;

use App\AgentNative\ApprovalBotDispatcher;
use App\AgentNative\ApprovalBotSender;
use App\Http\Controllers\Api\Controller;
use App\Models\Post;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class OutOfBandApprovalController extends Controller
{
    public function dispatch(
        Request $request,
        Post $post,
        ApprovalBotDispatcher $dispatcher,
        ApprovalBotSender $sender,
    ): JsonResponse {
        $workspace = $request->user()->currentWorkspace;
        $this->authorize('update', $workspace);
        abort_unless($post->workspace_id === $workspace->id, 404);

        $validated = $request->validate([
            'channel' => ['required', 'in:slack,telegram,whatsapp'],
            'ttl_hours' => ['nullable', 'integer', 'min:1', 'max:168'],
            'deliver' => ['nullable', 'boolean'],
            'target' => ['nullable', 'string', 'max:191'],
        ]);

        $card = $dispatcher->buildCard(
            post: $post,
            channel: $validated['channel'],
            ttlHours: (int) ($validated['ttl_hours'] ?? 24),
        );

        $delivery = (bool) ($validated['deliver'] ?? false)
            ? $sender->send($card, $validated['target'] ?? null)
            : null;

        return response()->json([
            'data' => $card,
            'delivery' => $delivery,
        ], 201);
    }

    public function callback(Request $request, ApprovalBotDispatcher $dispatcher): JsonResponse
    {
        $validated = $request->validate([
            'opaque_approval_id' => ['required', 'string', 'max:128'],
            'decision' => ['required', 'in:approved,rejected'],
            'signature' => ['required', 'string', 'size:64'],
            'actor_handle' => ['nullable', 'string', 'max:120'],
        ]);

        return response()->json([
            'data' => $dispatcher->handleCallback(
                opaqueApprovalId: $validated['opaque_approval_id'],
                decision: $validated['decision'],
                signature: $validated['signature'],
                actorHandle: $validated['actor_handle'] ?? null,
            ),
        ]);
    }
}
