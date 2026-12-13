<?php

declare(strict_types=1);

namespace App\Http\Controllers\App;

use App\Actions\Analytics\BuildGoodformHighlights;
use App\Actions\Analytics\BuildGoodformLearning;
use App\Actions\Analytics\BuildInstagramWorkspace;
use App\Actions\Analytics\BuildWorkspaceAnalyticsReport;
use App\Actions\Goodform\PublicTrendDesk;
use App\Actions\Goodform\WorkspaceTrendMatches;
use App\Http\Controllers\Controller;
use App\Models\AgentRun;
use App\Models\GoodformBrainRun;
use App\Models\InboxConversation;
use App\Support\GoodformMacPilot;
use Illuminate\Http\Request;
use Inertia\Inertia;
use Inertia\Response;

class GoodformController extends Controller
{
    public function __invoke(Request $request, BuildWorkspaceAnalyticsReport $analytics, BuildGoodformHighlights $highlights, BuildInstagramWorkspace $instagram): Response
    {
        $workspace = $request->user()->currentWorkspace;
        $this->authorize('view', $workspace);

        $input = $request->validate(['channel' => ['sometimes', 'uuid']]);

        return Inertia::render('goodform/Index', [
            'today' => [
                'mentions' => WorkspaceTrendMatches::find($workspace, app(PublicTrendDesk::class)->freshEvidence()),
                'conversations' => InboxConversation::query()->where('workspace_id', $workspace->id)->where('last_inbound_at', '>=', now()->subDay())->count(),
                'recipe' => AgentRun::query()->where('workspace_id', $workspace->id)->where('user_id', $request->user()->id)
                    ->whereNotNull('input->recipe_id')->latest()->first(['id', 'goal', 'status']),
                'pending' => $workspace->posts()->pendingApproval()->visiblePendingApprovalsFor($request->user())->count(),
                'failed' => $workspace->posts()->failed()->count(),
                'drafts' => $workspace->posts()->draft()->count(),
                'localMedia' => GoodformMacPilot::isLocal($request) && config('filesystems.default') === 'local',
                'latest' => GoodformBrainRun::query()->forAuthor($workspace, $request->user())->whereIn('status', ['complete', 'running'])->latest()->value('id'),
                'learning' => collect(app(BuildGoodformLearning::class)->report($workspace))->take(3)->map(fn ($row) => array_intersect_key($row, array_flip(['title', 'status', 'lift_percent', 'metric', 'window_hours'])))->values(),
            ],
            'instagram' => $instagram->execute($workspace, $input['channel'] ?? null),
            'connectedCount' => $workspace->socialAccounts()->connected()->count(),
            'highlights' => $highlights->execute($workspace),
            'report' => $analytics->forSelection(
                $workspace,
                ['timezone' => $request->user()->timezone],
                weekStart: $request->user()->week_starts_on,
            ),
        ]);
    }
}
