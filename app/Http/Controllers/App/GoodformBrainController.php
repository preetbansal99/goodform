<?php

declare(strict_types=1);

namespace App\Http\Controllers\App;

use App\Actions\Goodform\BuildBrainContext;
use App\Actions\Goodform\GoodformBrain;
use App\Actions\Goodform\PublicTrendDesk;
use App\Enums\BrainRunStatus;
use App\Http\Controllers\Controller;
use App\Http\Requests\App\Goodform\PrepareBrainRequest;
use App\Models\AnalyticsPublication;
use App\Models\GoodformBrainRun;
use App\Models\SocialAccount;
use App\Models\Workspace;
use App\Services\ChatGptPlan;
use App\Support\GoodformMacPilot;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Arr;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use Inertia\Inertia;
use Inertia\Response;

class GoodformBrainController extends Controller
{
    public function index(Request $request): Response
    {
        $author = $request->user();
        $workspace = $author->currentWorkspace;
        $this->authorize('view', $workspace);

        $id = $request->query('run');
        $active = null;
        if ($id !== null) {
            abort_unless(is_string($id) && Str::isUuid($id), 404);
            $active = $this->findRun($request, $id);
        }

        $provider = GoodformBrain::provider($workspace->id, $author->id);
        $registration = ($provider['chatgpt'] ?? null)?->registration ?? [];
        $history = GoodformBrainRun::query()->forAuthor($workspace, $author)
            ->latest()->latest('id')->limit(10)->get(['id', 'format', 'status', 'created_at']);

        $channels = $workspace->socialAccounts()->connected()->get();
        $requested = $request->query('channel_id');
        $channel = $channels->count() === 1 ? $channels->first() : null;
        if ($requested !== null) {
            abort_unless(is_string($requested) && Str::isUuid($requested), 404);
            $channel = $channels->firstWhere('id', $requested);
            abort_if($channel === null, 404);
        }
        $source = null;
        $sourceId = $request->query('source_id');
        if ($sourceId !== null) {
            abort_unless(is_string($sourceId) && Str::isUuid($sourceId), 404);
            try {
                $source = BuildBrainContext::source($channel, $sourceId);
            } catch (ValidationException) {
                abort(404);
            }
        }

        Inertia::encryptHistory();

        return Inertia::render('goodform/Brain', [
            'provider' => Arr::only($provider, ['provider', 'model', 'configured', 'local']),
            'chatgpt' => $provider['provider'] === ChatGptPlan::PROVIDER ? [
                'email' => $registration['email'] ?? null,
                'connected' => $provider['configured'],
                'manage_usage_url' => ChatGptPlan::MANAGE_USAGE,
            ] : null,
            'brandProfile' => [
                'configured' => $workspace->goodform_brand_profile !== null,
                'can_manage' => $author->can('update', $workspace),
            ],
            'run' => $active === null ? null : $this->runProps($active, $provider, $workspace),
            'history' => $history,
            'selection' => [
                'channel_id' => $channel?->id,
                'experiment' => $request->query('intent') === 'experiment',
                'source' => $source === null ? null : $this->sourceOption($source),
            ],
            'recentSources' => AnalyticsPublication::query()->whereBelongsTo($workspace)
                ->whereIn('social_account_id', $channels->modelKeys())->available()
                ->whereNotNull('provider_published_at')->latest('provider_published_at')->latest('id')
                ->groupLimit(8, 'social_account_id')
                ->get(['id', 'social_account_id', 'content_type', 'platform', 'excerpt', 'preview_metadata', 'provider_published_at'])
                ->map(fn (AnalyticsPublication $publication): array => $this->sourceOption($publication))->values(),
            'channelOptions' => $channels
                ->map(fn (SocialAccount $account): array => [
                    'id' => $account->id,
                    'label' => $account->accountDisplayName(),
                    'platform' => $account->platform->label(),
                ])->all(),
        ]);
    }

    /** @return array<string, mixed> */
    private function sourceOption(AnalyticsPublication $source): array
    {
        return [
            'id' => $source->id,
            'channel_id' => $source->social_account_id,
            'format' => $source->content_type->value,
            'label' => Str::limit($source->excerpt ?: $source->content_type->value, 120),
            'published_at' => $source->provider_published_at?->toIso8601String(),
            'has_image' => BuildBrainContext::imagePreview($source) !== null,
        ];
    }

    public function prepare(PrepareBrainRequest $request, PublicTrendDesk $trends): RedirectResponse
    {
        $author = $request->user();
        $evidence = [];
        if ($request->boolean('include_trends')) {
            $evidence = array_map(fn (array $source): array => [
                ...$source,
                'id' => 'trend:'.$source['id'],
                'kind' => 'trend',
            ], $trends->freshEvidence());
        }

        $run = GoodformBrain::prepare($author->currentWorkspace, $author, $request->validated(), $evidence);

        if ($request->boolean('generate_now') && $run->provider === ChatGptPlan::PROVIDER && ChatGptPlan::available()
            && app(ChatGptPlan::class)->connection($run->workspace_id, $author->id)?->allows('brain')) {
            GoodformBrain::generate($author->currentWorkspace, $run, $run->brief_hash, GoodformMacPilot::isLocal($request));
        }

        return $this->backToRun($run);
    }

    public function generate(Request $request, string $run): RedirectResponse
    {
        $brainRun = $this->findRun($request, $run);
        $allowed = $brainRun->provider === ChatGptPlan::PROVIDER && ChatGptPlan::available()
            && app(ChatGptPlan::class)->connection($brainRun->workspace_id, $request->user()->id)?->allows('brain');
        $input = $request->validate([
            'consent' => $allowed ? ['exclude'] : ['accepted'],
            'brief_hash' => ['required', 'string', 'size:64'],
        ]);
        GoodformBrain::generate($request->user()->currentWorkspace, $brainRun, $input['brief_hash'], GoodformMacPilot::isLocal($request));

        return $this->backToRun($brainRun);
    }

    public function draft(Request $request, string $run): RedirectResponse
    {
        $brainRun = $this->findRun($request, $run);
        $author = $request->user();
        $this->authorize('createPost', $author->currentWorkspace);
        $input = $request->validate([
            'candidate_id' => ['required', Rule::in(['A', 'B', 'C'])],
            'channel_id' => ['required', 'uuid'],
        ]);

        $post = GoodformBrain::createDraft($author->currentWorkspace, $author, $brainRun, $input['candidate_id'], $input['channel_id']);

        return redirect()->route('app.posts.edit', $post);
    }

    public function feedback(Request $request, string $run): RedirectResponse
    {
        $brainRun = $this->findRun($request, $run);
        $author = $request->user();
        $dimensions = GoodformBrain::FEEDBACK_DIMENSIONS;
        $scoreRules = [];
        foreach ($dimensions as $dimension) {
            $scoreRules["scores.{$dimension}"] = ['required', 'integer', 'between:1,5'];
        }

        $input = $request->validate([
            'candidate_id' => ['required', Rule::in(['A', 'B', 'C'])],
            'previous_id' => ['nullable', 'uuid'],
            'decision' => ['required', Rule::in(['keep', 'revise', 'reject'])],
            'reuse' => ['required', 'boolean'],
            'notes' => ['required', 'string', 'min:10', 'max:2000'],
            'scores' => ['required', 'array:'.implode(',', $dimensions)],
            ...$scoreRules,
        ]);

        GoodformBrain::saveFeedback($author->currentWorkspace, $author, $brainRun, $input);

        return $this->backToRun($brainRun);
    }

    private function findRun(Request $request, string $id): GoodformBrainRun
    {
        abort_unless(Str::isUuid($id), 404);
        $author = $request->user();
        $workspace = $author->currentWorkspace;
        $this->authorize('view', $workspace);

        return GoodformBrainRun::query()->forAuthor($workspace, $author)->findOrFail($id);
    }

    private function backToRun(GoodformBrainRun $run): RedirectResponse
    {
        return redirect()->route('goodform.brain.index', ['run' => $run->id]);
    }

    /**
     * @param  array{provider: string, model: string, hash: string, configured: bool, local?: bool}  $provider
     * @return array<string, mixed>
     */
    private function runProps(GoodformBrainRun $run, array $provider, Workspace $workspace): array
    {
        $brandProfileOutdated = $run->status === BrainRunStatus::Prepared && $run->hasOutdatedBrandProfile($workspace);

        return [
            'id' => $run->id,
            'format' => $run->format->value,
            'status' => $run->status->value,
            'model' => $run->model,
            'provider' => $run->provider,
            'brief_hash' => $run->brief_hash,
            'brief' => $run->context(),
            'expired' => $run->isExpired(),
            'brand_profile_outdated' => $brandProfileOutdated,
            'can_generate' => $run->status === BrainRunStatus::Prepared
                && ! $run->isExpired()
                && ! $brandProfileOutdated
                && $provider['configured']
                && hash_equals($run->configuration_hash, $provider['hash']),
            'result' => $run->result,
            'draft_ids' => (object) ($run->draft_ids ?? []),
            'feedback' => collect($run->feedback)->reverse()->unique('candidate_id')->values()->all(),
        ];
    }
}
