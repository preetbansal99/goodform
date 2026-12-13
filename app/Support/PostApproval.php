<?php

declare(strict_types=1);

namespace App\Support;

use App\Enums\Post\ApprovalDecision;
use App\Enums\Post\QueuePosition;
use App\Enums\Post\Status as PostStatus;
use App\Exceptions\Post\QueueBusyException;
use App\Models\Post;
use App\Models\User;
use Closure;
use Illuminate\Contracts\Cache\LockTimeoutException;
use Illuminate\Support\Arr;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * Approval belongs to the exact outbound composition of one post.
 */
class PostApproval
{
    /**
     * How long the approval lock outlives a crashed holder. Approving and
     * attaching media copy files under it, so it sits well above the slowest
     * save; a finished save releases it at once.
     */
    public const LOCK_SECONDS = 120;

    /** @var array<string, true> */
    private static array $held = [];

    public const array CHECKS = ['evidence', 'voice', 'rights'];

    private const array COMPOSITION_FIELDS = ['content', 'platform', 'social_account_id', 'content_type', 'meta', 'media'];

    /**
     * Single source of truth for every post field hashed by PostApproval::digest(),
     * used by both the Approval UI contract and automated visibility invariant tests.
     *
     * @return array{composition: list<string>, excluded_meta_keys: list<string>}
     */
    public static function digestedFields(): array
    {
        return [
            'composition' => self::COMPOSITION_FIELDS,
            'excluded_meta_keys' => [...PostPlatformMetaRules::SYSTEM_KEYS, 'channel_name'],
        ];
    }

    public static function isRequired(string $requestedStatus, ?Post $post = null): bool
    {
        if (! in_array($requestedStatus, [PostStatus::Scheduled->value, PostStatus::Publishing->value], true)) {
            return false;
        }

        return $post === null || ! self::hasApproval($post);
    }

    public static function hasApproval(Post $post): bool
    {
        return $post->approved_revision === $post->review_revision
            && $post->approved_at !== null
            && $post->approved_content_hash !== null
            && hash_equals($post->approved_content_hash, self::digest($post));
    }

    public static function assertRevision(Post $post, int $revision): void
    {
        if ($post->review_revision !== $revision) {
            throw ValidationException::withMessages(['review_revision' => __('posts.approvals.errors.revision_changed')]);
        }
    }

    public static function invalidateChangedComposition(Post $post): void
    {
        if (! $post->exists || ! $post->isDirty(self::COMPOSITION_FIELDS)) {
            return;
        }

        $previous = (new Post)->setRawAttributes($post->getRawOriginal(), sync: true);

        if (self::digest($post) === self::digest($previous)) {
            return;
        }

        $post->forceFill([
            'review_revision' => $previous->review_revision + 1,
            'approved_revision' => null,
            'approved_content_hash' => null,
            'approved_by' => null,
            'approved_at' => null,
        ]);
    }

    public static function digest(Post $post): string
    {
        $composition = [
            'content' => $post->content,
            'platform' => $post->platform?->value,
            'social_account_id' => $post->social_account_id,
            'content_type' => $post->content_type?->value,
            'media' => $post->media ?? [],
            'meta' => Arr::except($post->meta ?? [], [...PostPlatformMetaRules::SYSTEM_KEYS, 'channel_name']),
        ];

        return hash('sha256', json_encode(self::canonicalize($composition), JSON_THROW_ON_ERROR));
    }

    private static function canonicalize(array $value): array
    {
        if (! array_is_list($value)) {
            ksort($value);
        }

        foreach ($value as $key => $item) {
            if (is_array($item)) {
                $value[$key] = self::canonicalize($item);
            }
        }

        return $value;
    }

    /** @param array<string, bool> $checks */
    public static function recordDecision(Post $post, User $reviewer, ApprovalDecision $decision, array $checks = [], ?string $reason = null): void
    {
        DB::table('post_reviews')->insert([
            'post_id' => $post->id,
            'reviewer_id' => $reviewer->id,
            'revision' => $post->review_revision,
            'content_hash' => self::digest($post),
            'decision' => $decision->value,
            'checks' => $checks === [] ? null : json_encode($checks, JSON_THROW_ON_ERROR),
            'reason' => $reason,
            'created_at' => now(),
        ]);
    }

    /**
     * Runs `$work` holding the post's approval lock, once the post re-read from
     * the database is still pending, so approving, rejecting and editing a
     * request never interleave.
     *
     * @template TResult
     *
     * @param  Closure(): TResult  $work
     * @return TResult
     */
    public static function whilePending(Post $post, Closure $work): mixed
    {
        return self::locked($post, fn (): mixed => DB::transaction(function () use ($post, $work): mixed {
            $post->refreshForUpdate();

            if ($post->status !== PostStatus::PendingApproval) {
                throw ValidationException::withMessages(['post' => __('posts.approvals.errors.not_pending')]);
            }

            return $work();
        }));
    }

    /**
     * Runs `$work` holding the post's approval lock with the post re-read from
     * the database, whatever its status. Re-entrant within one process.
     *
     * @template TResult
     *
     * @param  Closure(): TResult  $work
     * @return TResult
     */
    public static function locked(Post $post, Closure $work): mixed
    {
        if (isset(self::$held[$post->id])) {
            return $work();
        }

        try {
            return Cache::lock("post-approval:{$post->id}", self::LOCK_SECONDS)->block(10, function () use ($post, $work): mixed {
                self::$held[$post->id] = true;

                try {
                    $post->refresh();

                    return $work();
                } finally {
                    unset(self::$held[$post->id]);
                }
            });
        } catch (LockTimeoutException) {
            throw new QueueBusyException;
        }
    }

    public static function isRequest(PostStatus $from, PostStatus $to): bool
    {
        return $to === PostStatus::PendingApproval && $from !== PostStatus::PendingApproval;
    }

    /**
     * Approval columns to write when a post moves between two statuses.
     *
     * @return array<string, mixed>
     */
    public static function transition(PostStatus $from, PostStatus $to, ?User $actor, ?QueuePosition $position = null): array
    {
        return match (true) {
            self::isRequest($from, $to) => [
                'approval_requested_at' => now(),
                'approval_requested_by' => $actor?->id,
                'approved_by' => null,
                'approved_at' => null,
                'approval_queue_position' => $position,
            ],
            $to === PostStatus::PendingApproval => ['approval_queue_position' => $position],
            $to === PostStatus::Draft => [
                'approval_requested_at' => null,
                'approval_requested_by' => null,
                'approval_queue_position' => null,
            ],
            default => [],
        };
    }
}
