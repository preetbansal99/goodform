<?php

declare(strict_types=1);

namespace App\Http\Controllers\App;

use App\Actions\Analytics\BuildGoodformLearning;
use App\Actions\Analytics\SyncTryPostPublication;
use App\Enums\Post\Status;
use App\Enums\SocialAccount\Platform;
use App\Models\GoodformExperiment;
use App\Models\GoodformObservation;
use App\Models\Post;
use App\Services\Social\ContentSanitizer;
use App\Support\PostApproval;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use Inertia\Inertia;
use Inertia\Response;

class GoodformLearningController extends Controller
{
    public function index(Request $request, BuildGoodformLearning $learning): Response
    {
        $workspace = $request->user()->currentWorkspace;
        $this->authorize('view', $workspace);

        $posts = $workspace->posts()
            ->whereIn('status', [Status::Draft, Status::Scheduled, Status::Published])
            ->whereIn('platform', Platform::analyticsValues())
            ->whereNotNull('social_account_id')
            ->whereNotNull('approved_revision')
            ->with('socialAccount')
            ->latest('approved_at')
            ->limit(100)
            ->get()
            ->filter(fn (Post $post): bool => PostApproval::hasApproval($post));

        return Inertia::render('goodform/Learning', [
            'posts' => $posts->map(fn (Post $post): array => [
                'id' => $post->id,
                'revision' => $post->review_revision,
                'label' => $this->title($post),
                'account' => $post->socialAccount->accountDisplayName(),
                'published' => $post->status === Status::Published,
            ])->values(),
            'experiments' => $learning->report($workspace),
            'factors' => GoodformExperiment::FACTORS,
            'metrics' => GoodformExperiment::METRICS,
            'windows' => GoodformObservation::WINDOWS,
        ]);
    }

    public function store(Request $request, BuildGoodformLearning $learning, SyncTryPostPublication $publication): RedirectResponse
    {
        $workspace = $request->user()->currentWorkspace;
        $this->authorize('createPost', $workspace);

        $input = $request->validate([
            'post_id' => ['required', 'uuid'],
            'review_revision' => ['required', 'integer', 'min:1'],
            'factor' => ['required', Rule::in(GoodformExperiment::FACTORS)],
            'hypothesis' => ['required', 'string', 'max:1500'],
            'metric' => ['required', Rule::in(array_keys(GoodformExperiment::METRICS))],
            'window_hours' => ['required', 'integer', Rule::in(GoodformObservation::WINDOWS)],
            'target_lift' => ['required', 'numeric', 'between:5,100'],
        ]);

        DB::transaction(function () use ($workspace, $input, $learning, $publication): void {
            $post = $workspace->posts()->lockForUpdate()->findOrFail($input['post_id']);
            $this->authorize('view', $post);
            PostApproval::assertRevision($post, (int) $input['review_revision']);

            $retrospective = $post->status === Status::Published;
            if (! PostApproval::hasApproval($post) || ! $post->hasChannel()
                || ! in_array($post->platform->value, Platform::analyticsValues(), true)
                || ! in_array($post->status, [Status::Draft, Status::Scheduled, Status::Published], true)
                || ($retrospective && $post->published_at === null)) {
                throw ValidationException::withMessages(['post_id' => 'Choose an approved post on a channel with insights.']);
            }

            $format = $publication->normalizedContentType($post);
            $baseline = $learning->baseline($post, $format, (int) $input['window_hours'], $input['metric'], $retrospective ? $post->published_at : now());

            GoodformExperiment::query()->firstOrCreate([
                'post_id' => $post->id,
                'review_revision' => $post->review_revision,
            ], [
                'workspace_id' => $workspace->id,
                'social_account_id' => $post->social_account_id,
                'content_hash' => PostApproval::digest($post),
                'format' => $format->value,
                'title' => $this->title($post),
                'factor' => $input['factor'],
                'hypothesis' => $input['hypothesis'],
                'metric' => $input['metric'],
                'window_hours' => (int) $input['window_hours'],
                'target_lift' => $input['target_lift'],
                'retrospective' => $retrospective,
                'baseline' => $baseline,
            ]);
        });

        return redirect()->route('app.goodform.learning');
    }

    private function title(Post $post): string
    {
        $content = app(ContentSanitizer::class)->plainText((string) $post->content);

        if (blank($content)) {
            return $post->platform->label().' post';
        }

        return Str::limit($content, 100);
    }
}
