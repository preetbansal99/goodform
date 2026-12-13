<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\Goodform;

use App\Actions\Goodform\BuildCarouselDeck;
use App\Http\Controllers\Api\Controller;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;

class CarouselController extends Controller
{
    public function generate(Request $request, BuildCarouselDeck $builder): JsonResponse
    {
        $workspace = $request->user()->currentWorkspace;
        $this->authorize('view', $workspace);

        $validated = $request->validate([
            'topic' => ['required', 'string', 'max:200'],
            'points' => ['nullable', 'array', 'max:8'],
            'points.*' => ['string', 'max:400'],
            'cta' => ['nullable', 'string', 'max:200'],
            'aspect_ratio' => ['nullable', 'in:4:5,1:1'],
        ]);

        $deck = $builder->build(
            workspace: $workspace,
            topic: $validated['topic'],
            points: (array) ($validated['points'] ?? []),
            cta: (string) ($validated['cta'] ?? 'Save this breakdown and follow for more.'),
            aspectRatio: (string) ($validated['aspect_ratio'] ?? '4:5'),
        );

        return response()->json(['data' => $deck]);
    }

    public function renderHtml(Request $request, BuildCarouselDeck $builder): Response
    {
        $workspace = $request->user()->currentWorkspace;
        $this->authorize('view', $workspace);

        $validated = $request->validate([
            'topic' => ['required', 'string', 'max:200'],
            'points' => ['nullable', 'array', 'max:8'],
            'points.*' => ['string', 'max:400'],
            'cta' => ['nullable', 'string', 'max:200'],
            'aspect_ratio' => ['nullable', 'in:4:5,1:1'],
        ]);

        $deck = $builder->build(
            workspace: $workspace,
            topic: $validated['topic'],
            points: (array) ($validated['points'] ?? []),
            cta: (string) ($validated['cta'] ?? 'Save this breakdown and follow for more.'),
            aspectRatio: (string) ($validated['aspect_ratio'] ?? '4:5'),
        );

        return response($builder->renderHtml($deck), 200, [
            'Content-Type' => 'text/html; charset=UTF-8',
        ]);
    }

    public function exportPdf(
        Request $request,
        BuildCarouselDeck $builder,
        \App\Actions\Goodform\ExportCarouselPdf $exporter,
    ): JsonResponse {
        $workspace = $request->user()->currentWorkspace;
        $this->authorize('view', $workspace);

        $validated = $request->validate([
            'topic' => ['required', 'string', 'max:200'],
            'points' => ['nullable', 'array', 'max:8'],
            'points.*' => ['string', 'max:400'],
            'cta' => ['nullable', 'string', 'max:200'],
            'aspect_ratio' => ['nullable', 'in:4:5,1:1'],
        ]);

        $deck = $builder->build(
            workspace: $workspace,
            topic: $validated['topic'],
            points: (array) ($validated['points'] ?? []),
            cta: (string) ($validated['cta'] ?? 'Save this breakdown and follow for more.'),
            aspectRatio: (string) ($validated['aspect_ratio'] ?? '4:5'),
        );

        return response()->json([
            'data' => $exporter->export($deck),
        ]);
    }
}
