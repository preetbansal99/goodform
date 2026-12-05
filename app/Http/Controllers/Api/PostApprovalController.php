<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api;

use App\Models\Post;

class PostApprovalController extends Controller
{
    public function approve(Post $post): never
    {
        $this->authorize('approve', $post);

        abort(403, __('posts.approvals.errors.human_review_required'));
    }

    public function reject(Post $post): never
    {
        $this->authorize('approve', $post);

        abort(403, __('posts.approvals.errors.human_review_required'));
    }
}
