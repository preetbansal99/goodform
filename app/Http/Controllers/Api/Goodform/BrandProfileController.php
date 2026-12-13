<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\Goodform;

use App\Actions\Goodform\BrandProfile;
use App\Http\Controllers\Api\Controller;
use App\Support\Idempotency;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class BrandProfileController extends Controller
{
    public function show(Request $request): JsonResponse
    {
        $workspace = $request->user()->currentWorkspace;
        $this->authorize('view', $workspace);

        return response()->json([
            'data' => BrandProfile::read($workspace),
        ]);
    }

    public function update(Request $request): JsonResponse
    {
        $workspace = $request->user()->currentWorkspace;
        $this->authorize('update', $workspace);

        $validated = $request->validate([
            'brand_markdown' => ['required', 'string', 'max:'.BrandProfile::MAX_BYTES],
        ]);

        $idempotencyKey = $request->header('Idempotency-Key') ?? $request->input('idempotency_key');

        $result = Idempotency::run(
            $workspace->id,
            'api:v1:goodform:brand-profile:update',
            is_string($idempotencyKey) ? $idempotencyKey : null,
            ['brand_markdown' => $validated['brand_markdown']],
            fn (): array => BrandProfile::update($workspace, $validated['brand_markdown']),
        );

        return response()
            ->json(['data' => $result['payload']])
            ->header('X-Idempotency-Replayed', $result['replayed'] ? 'true' : 'false');
    }

    public function destroy(Request $request): JsonResponse
    {
        $workspace = $request->user()->currentWorkspace;
        $this->authorize('update', $workspace);

        return response()->json([
            'data' => BrandProfile::clear($workspace),
        ]);
    }
}
