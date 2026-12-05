<?php

declare(strict_types=1);

namespace App\Http\Controllers\App;

use App\Actions\Post\Approval\ApprovePost;
use App\Actions\Post\Approval\RejectPost;
use App\Http\Requests\App\Post\ApprovePostRequest;
use App\Models\Post;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;

class PostApprovalController extends Controller
{
    public function approve(ApprovePostRequest $request, Post $post): RedirectResponse
    {
        ApprovePost::execute($post, $request->user(), $request->integer('review_revision'), $request->validated('checks'));

        return back();
    }

    public function reject(Request $request, Post $post): RedirectResponse
    {
        $this->authorize('approve', $post);

        $input = $request->validate([
            'review_revision' => ['required', 'integer', 'min:1'],
            'reason' => ['required', 'string', 'max:2000'],
        ]);

        RejectPost::execute($post, $request->user(), $request->integer('review_revision'), $input['reason']);

        return back();
    }
}
