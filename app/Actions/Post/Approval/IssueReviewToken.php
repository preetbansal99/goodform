<?php

declare(strict_types=1);

namespace App\Actions\Post\Approval;

use App\Models\ApprovalStage;
use App\Models\Post;
use App\Models\ReviewToken;
use App\Models\User;
use App\Support\PostApproval;
use Illuminate\Support\Str;

final class IssueReviewToken
{
    /**
     * Issue a passwordless external review link bound strictly to PostApproval::digest($post) and review_revision.
     *
     * @return array{token_id: string, plain_token: string, review_url: string, bound_revision: int, bound_content_hash: string, expires_at: string}
     */
    public function handle(
        Post $post,
        ?User $creator = null,
        ?ApprovalStage $stage = null,
        ?string $reviewerName = null,
        ?string $reviewerEmail = null,
        int $ttlHours = 72,
    ): array {
        $plainToken = Str::random(48);
        $digest = PostApproval::digest($post);
        $expiresAt = now()->addHours(max(1, min(336, $ttlHours)));

        $record = ReviewToken::create([
            'workspace_id' => $post->workspace_id,
            'post_id' => $post->id,
            'approval_stage_id' => $stage?->id,
            'created_by' => $creator?->id,
            'token_hash' => hash('sha256', $plainToken),
            'reviewer_name' => $reviewerName,
            'reviewer_email' => $reviewerEmail,
            'bound_revision' => (int) $post->review_revision,
            'bound_content_hash' => $digest,
            'expires_at' => $expiresAt,
        ]);

        return [
            'token_id' => $record->id,
            'plain_token' => $plainToken,
            'review_url' => url("/api/v1/goodform/external-reviews/{$plainToken}"),
            'bound_revision' => $record->bound_revision,
            'bound_content_hash' => $record->bound_content_hash,
            'expires_at' => $expiresAt->toIso8601String(),
        ];
    }
}
