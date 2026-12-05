<?php

declare(strict_types=1);

namespace App\Http\Controllers\App;

use App\Actions\Analytics\BuildGoodformHighlights;
use App\Actions\Analytics\BuildInstagramWorkspace;
use App\Actions\Analytics\BuildWorkspaceAnalyticsReport;
use App\Http\Controllers\Controller;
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
