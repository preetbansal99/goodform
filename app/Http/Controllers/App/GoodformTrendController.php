<?php

declare(strict_types=1);

namespace App\Http\Controllers\App;

use App\Actions\Goodform\PublicTrendDesk;
use App\Http\Controllers\Controller;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Inertia\Inertia;
use Inertia\Response;

final class GoodformTrendController extends Controller
{
    public function index(Request $request, PublicTrendDesk $desk): Response
    {
        $this->authorize('view', $request->user()->currentWorkspace);

        return Inertia::render('goodform/Trends', [
            'snapshot' => fn (): array => $desk->snapshot(),
        ]);
    }

    public function refresh(Request $request, PublicTrendDesk $desk): RedirectResponse
    {
        $this->authorize('view', $request->user()->currentWorkspace);

        $desk->refresh();

        return to_route('app.goodform.trends', status: 303);
    }
}
