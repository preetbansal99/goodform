<?php

declare(strict_types=1);

namespace App\Jobs;

use App\Actions\Post\FinalizePostPublication;
use App\Enums\Post\Status as PostStatus;
use App\Models\Post;
use App\Support\PostApproval;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Support\Facades\Log;
use Throwable;

class PublishPost implements ShouldQueue
{
    use Queueable;

    public int $tries = 1;

    public function __construct(public Post $post) {}

    public function handle(): void
    {
        $this->post->refresh();

        if ($this->post->status !== PostStatus::Publishing) {
            return;
        }

        if (! $this->post->hasChannel()) {
            app(FinalizePostPublication::class)->handle($this->post);

            return;
        }

        if (! PostApproval::hasApproval($this->post)) {
            $this->post->update([
                'status' => PostStatus::PendingApproval,
                ...PostApproval::transition(PostStatus::Publishing, PostStatus::PendingApproval, $this->post->user),
                'error_context' => [...($this->post->error_context ?? []), 'publish_abort_reason' => 'approval_revoked'],
            ]);

            return;
        }

        PublishToSocialPlatform::dispatch($this->post);
    }

    public function failed(?Throwable $exception): void
    {
        Log::error('PublishPost job failed', [
            'post_id' => $this->post->id,
            'error' => $exception?->getMessage(),
        ]);

        app(FinalizePostPublication::class)->handle($this->post);
    }
}
