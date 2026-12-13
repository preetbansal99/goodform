<?php

declare(strict_types=1);

namespace App\Http\Controllers\App;

use App\Actions\Analytics\BuildAnalyticsDiagnostics;
use App\Actions\Goodform\CalculatePostingStreak;
use App\Enums\SocialAccount\Status as SocialAccountStatus;
use App\Http\Controllers\Controller;
use App\Models\AgentRecipe;
use App\Models\GoodformBrainRun;
use App\Models\InboxConversation;
use App\Models\Post;
use App\Models\SocialAccount;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Inertia\Inertia;
use Inertia\Response;

class GoodformStudioController extends Controller
{
    public function studio(
        Request $request,
        BuildAnalyticsDiagnostics $diagnostics,
        CalculatePostingStreak $streakCalculator,
    ): Response {
        $workspace = $request->user()->currentWorkspace;
        $this->authorize('view', $workspace);

        $instagramPosts = Post::query()
            ->where('workspace_id', $workspace->id)
            ->where('platform', 'instagram')
            ->orderByDesc('scheduled_at')
            ->orderByDesc('created_at')
            ->limit(9)
            ->get(['id', 'content', 'status', 'scheduled_at', 'published_at'])
            ->map(static fn (Post $post): array => [
                'id' => $post->id,
                'content' => $post->content,
                'status' => (string) ($post->status?->value ?? 'draft'),
                'scheduled_at' => $post->scheduled_at?->toIso8601String(),
                'published_at' => $post->published_at?->toIso8601String(),
            ])->all();

        $threshold = now()->addHours(72);
        $oauthAtRisk = SocialAccount::query()
            ->where('workspace_id', $workspace->id)
            ->get()
            ->filter(static fn (SocialAccount $a): bool => $a->disconnected_at !== null
                || $a->status === SocialAccountStatus::Disconnected
                || ($a->token_expires_at !== null && $a->token_expires_at->lte($threshold)))
            ->values()
            ->map(static fn (SocialAccount $a): array => [
                'id' => $a->id,
                'platform' => (string) ($a->platform?->value ?? 'unknown'),
                'username' => $a->username,
                'status' => $a->disconnected_at !== null ? 'disconnected' : 'expiring_soon',
                'token_expires_at' => $a->token_expires_at?->toIso8601String(),
            ])->all();

        return Inertia::render('goodform/Studio', [
            'streak' => $streakCalculator->handle($workspace, $request->user()->timezone ?: 'UTC'),
            'instagramGrid' => $instagramPosts,
            'heatmap' => $diagnostics->bestTimeHeatmap($workspace, $request->user()->timezone ?: 'UTC'),
            'competitors' => $diagnostics->competitorBenchmarks($workspace),
            'oauthAtRisk' => $oauthAtRisk,
        ]);
    }

    public function inbox(Request $request): Response
    {
        $workspace = $request->user()->currentWorkspace;
        $this->authorize('view', $workspace);

        $conversations = InboxConversation::query()
            ->withCount('messages')
            ->with(['contact', 'messages' => fn ($query) => $query->where('workspace_id', $workspace->id)->latest()->limit(10)])
            ->where('workspace_id', $workspace->id)
            ->latest('last_inbound_at')
            ->limit(50)
            ->get()
            ->map(static fn (InboxConversation $c): array => [
                'id' => $c->id,
                'platform' => $c->platform,
                'channel_type' => $c->channel_type,
                'status' => $c->status,
                'handle' => $c->contact?->handle ?? $c->external_thread_id,
                'country_code' => $c->contact?->country_code,
                'private_reply_sent' => $c->private_reply_sent,
                'ai_suggested_reply' => $c->ai_suggested_reply,
                'last_inbound_at' => $c->last_inbound_at?->toIso8601String(),
                'messages_count' => $c->messages_count,
                'messages' => $c->messages->reverse()->values()->map->only(['id', 'direction', 'body'])->all(),
            ])->all();

        $rules = \App\Models\DmAutomationRule::query()
            ->where('workspace_id', $workspace->id)
            ->latest()
            ->get()
            ->map(static fn (\App\Models\DmAutomationRule $r): array => [
                'id' => $r->id,
                'name' => $r->name,
                'platform' => $r->platform,
                'trigger_event' => $r->trigger_event,
                'keywords' => $r->keywords ?? [],
                'reply_template' => $r->reply_template,
                'hourly_cap' => (int) $r->hourly_cap,
                'approval_mode' => $r->approval_mode ?? \App\Models\DmAutomationRule::APPROVAL_PER_DM,
                'approved_at' => $r->approved_at?->toIso8601String(),
                'rule_digest' => $r->ruleDigest(),
                'active' => (bool) $r->active,
            ])->all();

        return Inertia::render('goodform/Inbox', [
            'conversations' => $conversations,
            'rules' => $rules,
        ]);
    }

    public function outline(Request $request, Post $post): JsonResponse
    {
        $author = $request->user();
        abort_unless($post->workspace_id === $author->current_workspace_id, 404);
        $this->authorize('view', $post);
        $run = GoodformBrainRun::query()->forAuthor($author->currentWorkspace, $author)
            ->where(fn ($query) => $query->where('draft_ids->A', $post->id)->orWhere('draft_ids->B', $post->id)->orWhere('draft_ids->C', $post->id))->first();
        $candidate = $run ? collect($run->result['candidates'])->firstWhere('id', array_search($post->id, $run->draft_ids, true)) : null;

        return response()->json(['title' => $candidate['title'] ?? null, 'points' => $candidate['outline'] ?? []]);
    }

    public function toggle(Request $request, AgentRecipe $recipe): JsonResponse
    {
        $workspace = $request->user()->currentWorkspace;
        $this->authorize('update', $workspace);
        abort_unless($recipe->workspace_id === $workspace->id, 404);
        $recipe->update($request->validate(['active' => ['required', 'boolean']]));

        return response()->json(['active' => $recipe->active]);
    }

    public function recipes(Request $request): Response
    {
        $workspace = $request->user()->currentWorkspace;
        $this->authorize('view', $workspace);

        $recipes = AgentRecipe::query()
            ->where('workspace_id', $workspace->id)
            ->latest()
            ->get()
            ->map(static fn (AgentRecipe $r): array => [
                'id' => $r->id,
                'name' => $r->name,
                'natural_language_prompt' => $r->natural_language_prompt,
                'trigger_event' => $r->trigger_event,
                'specialist' => $r->specialist,
                'action_plan' => $r->action_plan ?? [],
                'require_human_review' => $r->require_human_review,
                'active' => $r->active,
                'last_triggered_at' => $r->last_triggered_at?->toIso8601String(),
            ])->all();

        return Inertia::render('goodform/Recipes', [
            'recipes' => $recipes,
            'recentRuns' => $workspace->getConnection()->table('agent_runs')
                ->where('workspace_id', $workspace->id)->where('user_id', $request->user()->id)
                ->whereNotNull('input->recipe_id')->latest()->limit(15)->get(['id', 'status', 'goal', 'created_at']),
        ]);
    }
}
