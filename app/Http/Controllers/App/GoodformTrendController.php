<?php

declare(strict_types=1);

namespace App\Http\Controllers\App;

use App\Actions\Goodform\PublicTrendDesk;
use App\Http\Controllers\Controller;
use Illuminate\Http\Request;
use Inertia\Inertia;
use Inertia\Response;

final class GoodformTrendController extends Controller
{
    public function __invoke(Request $request, PublicTrendDesk $desk): Response
    {
        $this->authorize('view', $request->user()->currentWorkspace);

        return Inertia::render('goodform/Trends', [
            'snapshot' => fn (): array => $desk->snapshot(),
        ]);
    }
}
