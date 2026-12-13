<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\Goodform;

use App\Actions\Post\Approval\IssueReviewToken;
use App\Actions\Post\Approval\RecordExternalGuestApproval;
use App\Http\Controllers\Api\Controller;
use App\Models\ApprovalStage;
use App\Models\Post;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class ExternalReviewController extends Controller
{
    public function addStage(Request $request, Post $post): JsonResponse
    {
        $workspace = $request->user()->currentWorkspace;
        $this->authorize('update', $workspace);
        abort_unless($post->workspace_id === $workspace->id, 404);

        $validated = $request->validate([
            'stage_order' => ['required', 'integer', 'min:1', 'max:10'],
            'label' => ['required', 'string', 'max:120'],
            'approver_type' => ['nullable', 'in:internal_user,external_guest'],
            'approver_email' => ['nullable', 'email', 'max:191'],
        ]);

        $stage = ApprovalStage::create([
            'workspace_id' => $workspace->id,
            'post_id' => $post->id,
            'stage_order' => (int) $validated['stage_order'],
            'label' => trim($validated['label']),
            'approver_type' => $validated['approver_type'] ?? 'external_guest',
            'approver_email' => $validated['approver_email'] ?? null,
            'status' => 'pending',
        ]);

        return response()->json(['data' => $stage], 201);
    }

    public function issue(Request $request, Post $post, IssueReviewToken $issuer): JsonResponse
    {
        $workspace = $request->user()->currentWorkspace;
        $this->authorize('update', $workspace);
        abort_unless($post->workspace_id === $workspace->id, 404);

        $validated = $request->validate([
            'approval_stage_id' => ['nullable', 'uuid'],
            'reviewer_name' => ['nullable', 'string', 'max:120'],
            'reviewer_email' => ['nullable', 'email', 'max:191'],
            'ttl_hours' => ['nullable', 'integer', 'min:1', 'max:336'],
        ]);

        $stage = isset($validated['approval_stage_id'])
            ? ApprovalStage::query()->where('post_id', $post->id)->find($validated['approval_stage_id'])
            : null;

        $issued = $issuer->handle(
            post: $post,
            creator: $request->user(),
            stage: $stage,
            reviewerName: $validated['reviewer_name'] ?? null,
            reviewerEmail: $validated['reviewer_email'] ?? null,
            ttlHours: (int) ($validated['ttl_hours'] ?? 72),
        );

        return response()->json(['data' => $issued], 201);
    }

    public function show(string $token, RecordExternalGuestApproval $recorder): JsonResponse
    {
        return response()->json([
            'data' => $recorder->inspect($token),
        ]);
    }

    public function decide(Request $request, string $token, RecordExternalGuestApproval $recorder): JsonResponse
    {
        $validated = $request->validate([
            'decision' => ['required', 'in:approved,changes_requested'],
            'feedback' => ['nullable', 'string', 'max:2000'],
            'reviewer_name' => ['nullable', 'string', 'max:120'],
        ]);

        return response()->json([
            'data' => $recorder->decide(
                plainToken: $token,
                decision: $validated['decision'],
                feedback: $validated['feedback'] ?? null,
                reviewerName: $validated['reviewer_name'] ?? null,
            ),
        ]);
    }
}
