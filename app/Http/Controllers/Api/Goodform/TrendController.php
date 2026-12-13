<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\Goodform;

use App\Actions\Goodform\PublicTrendDesk;
use App\Actions\Goodform\QueryPublicTrends;
use App\Http\Controllers\Api\Controller;
use App\Jobs\RefreshGoodformPublicTrends;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

class TrendController extends Controller
{
    public function index(Request $request, PublicTrendDesk $desk): JsonResponse
    {
        $workspace = $request->user()->currentWorkspace;
        $this->authorize('view', $workspace);

        $validated = $request->validate([
            'source' => ['nullable', 'string', 'max:50'],
            'query' => ['nullable', 'string', 'max:120'],
            'limit' => ['sometimes', 'integer', 'min:1', 'max:'.QueryPublicTrends::MAX_LIMIT],
            'cursor' => ['nullable', 'string', 'max:64'],
            'verbosity' => ['sometimes', 'string', Rule::in(['summary', 'full'])],
        ]);

        return response()->json([
            'data' => QueryPublicTrends::execute($desk, $validated),
        ]);
    }

    public function refresh(Request $request): JsonResponse
    {
        $workspace = $request->user()->currentWorkspace;
        $this->authorize('view', $workspace);

        RefreshGoodformPublicTrends::dispatch();

        return response()->json([
            'data' => [
                'status' => 'queued',
                'message' => 'Trend desk refresh queued asynchronously.',
            ],
        ], 202);
    }
}
