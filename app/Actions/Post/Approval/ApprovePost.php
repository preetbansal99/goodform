<?php

declare(strict_types=1);

namespace App\Actions\Post\Approval;

use App\Actions\Goodform\RecordLearningExperiment;
use App\Enums\Post\ApprovalDecision;
use App\Enums\Post\Status as PostStatus;
use App\Enums\PostPlatform\ContentType;
use App\Enums\SocialAccount\GatedFeature;
use App\Models\Post;
use App\Models\User;
use App\Support\ChannelPermissions;
use App\Support\PostApproval;
use App\Support\PostStatusRules;
use App\Support\ThreadReplies;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\ValidationException;

class ApprovePost
{
    /**
     * @param  array<string, bool>  $checks
     */
    public static function execute(Post $post, User $approver, int $revision, array $checks): Post
    {
        return PostApproval::whilePending($post, function () use ($post, $approver, $revision, $checks): Post {
            Gate::forUser($approver)->authorize('approve', $post);
            PostApproval::assertRevision($post, $revision);

            foreach (PostApproval::CHECKS as $check) {
                if (data_get($checks, $check) !== true) {
                    throw ValidationException::withMessages(["checks.{$check}" => __('validation.accepted', ['attribute' => $check])]);
                }
            }

            PostStatusRules::assertStoredPostPublishable($post);

            if ($post->socialAccount !== null
                && GatedFeature::ThreadReplies->isRequiredToPublish($post->meta)
                && ThreadReplies::supportsPostType($post->socialAccount->platform, ContentType::forPost($post, $post->socialAccount->platform))
                && ChannelPermissions::enabled($post->socialAccount->platform, GatedFeature::ThreadReplies)
                && ChannelPermissions::lacks($post->socialAccount, GatedFeature::ThreadReplies)) {
                throw ValidationException::withMessages([
                    GatedFeature::ThreadReplies->postValidationField() => ChannelPermissions::reconnectMessage(
                        $post->socialAccount->platform,
                        GatedFeature::ThreadReplies,
                        $approver->can('manageAccounts', $post->socialAccount->workspace),
                    ),
                ]);
            }

            $requester = $post->approvalRequester();

            PostApproval::recordDecision($post, $approver, ApprovalDecision::Approved, $checks);

            $post->forceFill([
                'status' => PostStatus::Draft,
                'schedule_mode' => null,
                'approval_queue_position' => null,
                'approved_by' => $approver->id,
                'approved_at' => now(),
                'approved_revision' => $post->review_revision,
                'approved_content_hash' => PostApproval::digest($post),
            ])->save();

            RecordLearningExperiment::fromDirection($post, $approver);
            NotifyApprovalDecision::execute($post, ApprovalDecision::Approved, $approver, $requester);

            return $post;
        });
    }
}
