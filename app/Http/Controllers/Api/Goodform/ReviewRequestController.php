<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\Goodform;

use App\Actions\Post\Approval\RequestHumanReview;
use App\Http\Controllers\Api\Controller;
use App\Models\Post;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class ReviewRequestController extends Controller
{
    public function store(Request $request, Post $post): JsonResponse
    {
        $workspace = $request->user()->currentWorkspace;

        if ($post->workspace_id !== $workspace->id) {
            abort(404, 'Post not found.');
        }

        $this->authorize('update', $post);

        $validated = $request->validate([
            'review_revision' => ['nullable', 'integer', 'min:1'],
        ]);

        $handoff = RequestHumanReview::execute(
            $post,
            $request->user(),
            isset($validated['review_revision']) ? (int) $validated['review_revision'] : null,
        );

        return response()->json([
            'data' => $handoff,
        ]);
    }
}
