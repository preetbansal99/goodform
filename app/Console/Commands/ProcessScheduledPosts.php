<?php

declare(strict_types=1);

namespace App\Console\Commands;

use App\Enums\Post\Status as PostStatus;
use App\Jobs\PublishPost;
use App\Jobs\PublishToSocialPlatform;
use App\Models\Post;
use App\Support\PostApproval;
use App\Support\Social\LimitRetryPolicy;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;
use Throwable;

class ProcessScheduledPosts extends Command
{
    protected $signature = 'posts:process-scheduled';

    protected $description = 'Process scheduled posts and network limit retries that are due for publishing';

    public function handle(): void
    {
        Post::query()
            ->due()
            ->each(function (Post $post) {
                try {
                    $this->claimScheduledPost($post);
                } catch (Throwable $exception) {
                    report($exception);
                }
            });

        $this->dispatchDueLimitRetries();
    }

    private function claimScheduledPost(Post $candidate): void
    {
        DB::transaction(function () use ($candidate): void {
            $post = Post::query()->due()->lockForUpdate()->find($candidate->id);

            if ($post === null) {
                return;
            }

            if (! PostApproval::hasApproval($post)) {
                $post->update([
                    'status' => PostStatus::PendingApproval,
                    ...PostApproval::transition(PostStatus::Scheduled, PostStatus::PendingApproval, $post->user),
                ]);

                return;
            }

            $post->markAsPublishing();
            PublishPost::dispatch($post)->afterCommit();
        });
    }

    /**
     * Posts a network refused for a limit wait in the database, not in a
     * delayed job, so a worker restart never loses them. Clearing retry_at
     * claims the post, so each retry is dispatched once.
     */
    private function dispatchDueLimitRetries(): void
    {
        Post::query()
            ->dueForLimitRetry()
            ->each(function (Post $post): void {
                try {
                    if (! PostApproval::hasApproval($post)) {
                        $post->update([
                            'status' => PostStatus::PendingApproval,
                            'retry_at' => null,
                            ...PostApproval::transition($post->status, PostStatus::PendingApproval, $post->user),
                            'error_context' => [...($post->error_context ?? []), 'publish_abort_reason' => 'approval_revoked'],
                        ]);

                        return;
                    }

                    $claimed = Post::query()
                        ->whereKey($post->id)
                        ->dueForLimitRetry()
                        ->toBase()
                        ->update(['retry_at' => null, 'publication_updated_at' => now()]);

                    if ($claimed) {
                        PublishToSocialPlatform::dispatch(
                            $post,
                            LimitRetryPolicy::UNIQUE_ATTEMPT_OFFSET + LimitRetryPolicy::retriesSoFar($post->error_context),
                        );
                    }
                } catch (Throwable $exception) {
                    report($exception);
                }
            });
    }
}
