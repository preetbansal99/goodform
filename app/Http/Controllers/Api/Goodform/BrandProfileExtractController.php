<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\Goodform;

use App\Actions\Goodform\ExtractBrandProfile;
use App\Http\Controllers\Api\Controller;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class BrandProfileExtractController extends Controller
{
    public function store(Request $request, ExtractBrandProfile $extractor): JsonResponse
    {
        $workspace = $request->user()->currentWorkspace;
        $this->authorize('update', $workspace);

        $validated = $request->validate([
            'url' => ['nullable', 'string', 'max:500'],
            'handle' => ['nullable', 'string', 'max:120'],
            'apply' => ['nullable', 'boolean'],
            'allow_network' => ['nullable', 'boolean'],
        ]);

        $result = $extractor->handle(
            workspace: $workspace,
            url: $validated['url'] ?? null,
            handle: $validated['handle'] ?? null,
            apply: (bool) ($validated['apply'] ?? false),
            allowNetwork: (bool) ($validated['allow_network'] ?? true),
        );

        return response()->json(['data' => $result]);
    }
}
