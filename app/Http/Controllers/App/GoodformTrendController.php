<?php

declare(strict_types=1);

namespace App\Http\Controllers\App;

use App\Actions\Goodform\PublicTrendDesk;
use App\Actions\Goodform\WorkspaceTrendMatches;
use App\Http\Controllers\Controller;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Inertia\Inertia;
use Inertia\Response;

final class GoodformTrendController extends Controller
{
    public function index(Request $request, PublicTrendDesk $desk): Response
    {
        $workspace = $request->user()->currentWorkspace;
        $this->authorize('view', $workspace);

        return Inertia::render('goodform/Trends', [
            'snapshot' => fn (): array => $desk->snapshot(),
            'matches' => function () use ($desk, $workspace): array {
                $snapshot = $desk->snapshot();
                $allItems = collect($snapshot['sources'] ?? [])
                    ->flatMap(fn (array $source): array => array_map(
                        fn (array $item): array => [...$item, 'source_name' => $source['name'] ?? ''],
                        $source['items'] ?? [],
                    ))
                    ->all();

                return WorkspaceTrendMatches::find($workspace, $allItems);
            },
        ]);
    }

    public function refresh(Request $request, PublicTrendDesk $desk): RedirectResponse
    {
        $this->authorize('view', $request->user()->currentWorkspace);

        $desk->refresh();

        return to_route('app.goodform.trends', status: 303);
    }
}
