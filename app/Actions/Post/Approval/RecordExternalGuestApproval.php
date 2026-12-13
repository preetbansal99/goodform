<?php

declare(strict_types=1);

namespace App\Actions\Post\Approval;

use App\Enums\Post\Status as PostStatus;
use App\Models\ApprovalStage;
use App\Models\Post;
use App\Models\ReviewToken;
use App\Support\PostApproval;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

final class RecordExternalGuestApproval
{
    /**
     * Build a sanitized guest preview payload (NEVER exposes internal post notes or workspace secrets).
     *
     * @return array<string, mixed>
     */
    public function inspect(string $plainToken): array
    {
        $token = $this->resolveToken($plainToken);
        $post = $token->post()->firstOrFail();
        $currentDigest = PostApproval::digest($post);
        $isStale = ! hash_equals($token->bound_content_hash, $currentDigest)
            || (int) $post->review_revision !== (int) $token->bound_revision;

        return [
            'post' => [
                'id' => $post->id,
                'platform' => $post->platform?->value,
                'content' => $post->content,
                'media' => $post->media ?? [],
                'scheduled_at' => $post->scheduled_at?->toIso8601String(),
                'review_revision' => (int) $post->review_revision,
            ],
            'stage' => $token->stage ? [
                'id' => $token->stage->id,
                'stage_order' => $token->stage->stage_order,
                'label' => $token->stage->label,
                'status' => $token->stage->status,
            ] : null,
            'reviewer_name' => $token->reviewer_name,
            'bound_revision' => $token->bound_revision,
            'bound_content_hash' => $token->bound_content_hash,
            'is_stale' => $isStale,
            'usable' => $token->isUsable() && ! $isStale,
            'expires_at' => $token->expires_at->toIso8601String(),
        ];
    }

    /**
     * Record an external guest decision (approve or request_changes), strictly verifying PostApproval::digest().
     *
     * @return array<string, mixed>
     */
    public function decide(
        string $plainToken,
        string $decision,
        ?string $feedback = null,
        ?string $reviewerName = null,
    ): array {
        if (! in_array($decision, ['approved', 'changes_requested'], true)) {
            throw ValidationException::withMessages(['decision' => 'Decision must be approved or changes_requested.']);
        }

        $token = $this->resolveToken($plainToken);
        if (! $token->isUsable()) {
            throw ValidationException::withMessages(['token' => 'This review link is expired, revoked, or already used.']);
        }

        /** @var Post $post */
        $post = $token->post()->firstOrFail();

        return PostApproval::locked($post, function () use ($token, $post, $decision, $feedback, $reviewerName): array {
            return DB::transaction(function () use ($token, $post, $decision, $feedback, $reviewerName): array {
                $token->refresh();
                $post->refresh();

                if (! $token->isUsable()) {
                    throw ValidationException::withMessages(['token' => 'This review link was already used.']);
                }

                $currentDigest = PostApproval::digest($post);
                if (
                    ! hash_equals($token->bound_content_hash, $currentDigest)
                    || (int) $post->review_revision !== (int) $token->bound_revision
                ) {
                    throw ValidationException::withMessages([
                        'review_revision' => 'Post content changed after this review link was issued. Request a fresh review link.',
                    ]);
                }

                $token->forceFill([
                    'reviewer_name' => $reviewerName ?: $token->reviewer_name,
                    'used_at' => now(),
                ])->save();

                if ($token->stage !== null) {
                    $token->stage->forceFill([
                        'status' => $decision,
                        'approved_content_hash' => $decision === 'approved' ? $currentDigest : null,
                        'approved_revision' => $decision === 'approved' ? (int) $post->review_revision : null,
                        'feedback' => $feedback,
                        'decided_at' => now(),
                    ])->save();
                }

                $pendingStages = ApprovalStage::query()
                    ->where('post_id', $post->id)
                    ->where('status', '!=', 'approved')
                    ->count();

                $allStagesApproved = $decision === 'approved' && $pendingStages === 0;

                if ($allStagesApproved) {
                    $post->forceFill([
                        'approved_revision' => (int) $post->review_revision,
                        'approved_content_hash' => $currentDigest,
                        'approved_at' => now(),
                    ])->save();
                } elseif ($decision === 'changes_requested') {
                    $post->forceFill([
                        'status' => PostStatus::Draft,
                        'approved_revision' => null,
                        'approved_content_hash' => null,
                        'approved_at' => null,
                    ])->save();
                }

                return [
                    'post_id' => $post->id,
                    'decision' => $decision,
                    'bound_revision' => (int) $post->review_revision,
                    'bound_content_hash' => $currentDigest,
                    'all_stages_approved' => $allStagesApproved,
                    'remaining_stages' => $pendingStages,
                ];
            });
        });
    }

    private function resolveToken(string $plainToken): ReviewToken
    {
        $token = ReviewToken::query()
            ->where('token_hash', hash('sha256', $plainToken))
            ->first();

        if ($token === null) {
            throw ValidationException::withMessages(['token' => 'Invalid external review link.']);
        }

        return $token;
    }
}
