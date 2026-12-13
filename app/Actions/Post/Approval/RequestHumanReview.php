<?php

declare(strict_types=1);

namespace App\Actions\Post\Approval;

use App\Enums\Post\Status as PostStatus;
use App\Models\Post;
use App\Models\User;
use App\Support\PostApproval;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * Transitions a draft post into PendingApproval (or returns the current
 * revision-bound handoff state) so autonomous agents can hand off cleanly
 * to a human reviewer without hitting 403 approval errors.
 */
final class RequestHumanReview
{
    /**
     * @return array{
     *     status: string,
     *     post_id: string,
     *     post_status: string,
     *     review_revision: int,
     *     content_hash: string,
     *     review_url: string,
     *     message: string
     * }
     */
    public static function execute(Post $post, User $actor, ?int $expectedRevision = null): array
    {
        return PostApproval::locked($post, function () use ($post, $actor, $expectedRevision): array {
            return DB::transaction(function () use ($post, $actor, $expectedRevision): array {
                $post->refreshForUpdate();

                if ($expectedRevision !== null) {
                    PostApproval::assertRevision($post, $expectedRevision);
                }

                $contentHash = PostApproval::digest($post);
                $reviewUrl = route('app.posts.index', ['tab' => 'approvals', 'post' => $post->id]);

                if (PostApproval::hasApproval($post)) {
                    return [
                        'status' => 'already_approved',
                        'post_id' => $post->id,
                        'post_status' => $post->status->value,
                        'review_revision' => $post->review_revision,
                        'content_hash' => $contentHash,
                        'review_url' => $reviewUrl,
                        'message' => 'This exact post revision is already approved by a human reviewer.',
                    ];
                }

                if (! in_array($post->status, [PostStatus::Draft, PostStatus::PendingApproval], true)) {
                    throw ValidationException::withMessages([
                        'post_id' => 'Only draft or pending_approval posts can be submitted for human review.',
                    ]);
                }

                $wasDraft = $post->status === PostStatus::Draft;

                if ($wasDraft) {
                    $post->forceFill([
                        'status' => PostStatus::PendingApproval,
                        ...PostApproval::transition(PostStatus::Draft, PostStatus::PendingApproval, $actor),
                    ])->save();

                    NotifyApprovalRequested::execute(collect([$post]), $actor);
                }

                return [
                    'status' => 'awaiting_human_review',
                    'post_id' => $post->id,
                    'post_status' => $post->status->value,
                    'review_revision' => $post->review_revision,
                    'content_hash' => $contentHash,
                    'review_url' => $reviewUrl,
                    'message' => 'Human review is required in the Goodform workspace before this post can be scheduled or published. Share the review_url with an authorized reviewer and wait for approval of this exact revision.',
                ];
            });
        });
    }
}
