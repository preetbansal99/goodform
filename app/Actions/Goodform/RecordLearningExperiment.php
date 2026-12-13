<?php

declare(strict_types=1);

namespace App\Actions\Goodform;

use App\Actions\Analytics\BuildGoodformLearning;
use App\Actions\Analytics\SyncTryPostPublication;
use App\Enums\Post\Status;
use App\Enums\SocialAccount\Platform;
use App\Models\GoodformBrainRun;
use App\Models\GoodformExperiment;
use App\Models\Post;
use App\Models\User;
use App\Models\Workspace;
use App\Services\Social\ContentSanitizer;
use App\Support\PostApproval;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

final class RecordLearningExperiment
{
    /**
     * @param  array{
     *     post_id: string,
     *     review_revision: int,
     *     factor: string,
     *     hypothesis: string,
     *     metric: string,
     *     window_hours: int,
     *     target_lift: float|int
     * }  $input
     */
    public static function execute(
        Workspace $workspace,
        User $actor,
        array $input,
        BuildGoodformLearning $learning,
        SyncTryPostPublication $publication,
    ): GoodformExperiment {
        return DB::transaction(function () use ($workspace, $actor, $input, $learning, $publication): GoodformExperiment {
            $post = $workspace->posts()->lockForUpdate()->findOrFail($input['post_id']);
            Gate::forUser($actor)->authorize('view', $post);
            PostApproval::assertRevision($post, (int) $input['review_revision']);

            $retrospective = $post->status === Status::Published;
            if (
                ! PostApproval::hasApproval($post)
                || ! $post->hasChannel()
                || ! in_array($post->platform->value, Platform::analyticsValues(), true)
                || ! in_array($post->status, [Status::Draft, Status::Scheduled, Status::Published], true)
                || ($retrospective && $post->published_at === null)
            ) {
                throw ValidationException::withMessages([
                    'post_id' => 'Choose an approved post on a channel with insights.',
                ]);
            }

            $format = $publication->normalizedContentType($post);
            $baseline = $learning->baseline(
                $post,
                $format,
                (int) $input['window_hours'],
                $input['metric'],
                $retrospective ? $post->published_at : now(),
            );

            return GoodformExperiment::query()->firstOrCreate([
                'post_id' => $post->id,
                'review_revision' => $post->review_revision,
            ], [
                'workspace_id' => $workspace->id,
                'social_account_id' => $post->social_account_id,
                'content_hash' => PostApproval::digest($post),
                'format' => $format->value,
                'title' => self::title($post),
                'factor' => $input['factor'],
                'hypothesis' => $input['hypothesis'],
                'metric' => $input['metric'],
                'window_hours' => (int) $input['window_hours'],
                'target_lift' => $input['target_lift'],
                'retrospective' => $retrospective,
                'baseline' => $baseline,
            ]);
        });
    }

    public static function fromDirection(Post $post, User $actor): void
    {
        if (! $post->hasChannel() || ! in_array($post->platform?->value, Platform::analyticsValues(), true)) {
            return;
        }
        $run = GoodformBrainRun::query()->where('workspace_id', $post->workspace_id)
            ->where(fn ($query) => $query->where('draft_ids->A', $post->id)->orWhere('draft_ids->B', $post->id)->orWhere('draft_ids->C', $post->id))->first();
        if (! $run) {
            return;
        }
        $id = array_search($post->id, $run->draft_ids, true);
        $direction = collect($run->result['candidates'] ?? [])->firstWhere('id', $id);
        if (! $direction) {
            return;
        }
        $plan = $direction['experiment'];
        $metric = str_replace(' ', '_', strtolower(trim($plan['primary_metric'])));
        $metric = array_key_exists($metric, GoodformExperiment::METRICS) ? $metric : 'views';
        self::execute($post->workspace, $actor, [
            'post_id' => $post->id, 'review_revision' => $post->review_revision,
            'factor' => Str::limit($plan['change'], 180),
            'hypothesis' => $direction['hypothesis'],
            'metric' => $metric, 'window_hours' => $plan['window_hours'], 'target_lift' => 10,
        ], app(BuildGoodformLearning::class), app(SyncTryPostPublication::class));
    }

    private static function title(Post $post): string
    {
        $content = app(ContentSanitizer::class)->plainText((string) $post->content);

        if (blank($content)) {
            return $post->platform->label().' post';
        }

        return Str::limit($content, 100);
    }
}
