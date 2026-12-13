<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\Goodform;

use App\Http\Controllers\Api\Controller;
use App\Models\CarouselTemplate;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Storage;
use Symfony\Component\HttpFoundation\StreamedResponse;

class CarouselTemplateController extends Controller
{
    /**
     * Built-in starter presets available to every workspace.
     *
     * @return list<array<string, mixed>>
     */
    public static function presets(): array
    {
        return [
            [
                'id' => 'preset:dark-editorial',
                'name' => 'Dark Editorial',
                'aspect_ratio' => '9:16',
                'layout_style' => 'editorial',
                'bg_color' => '#141619',
                'fg_color' => '#F8FAFC',
                'accent_color' => '#ECA477',
                'font_family' => 'Georgia, serif',
                'overlay_opacity' => 0.40,
                'is_default' => false,
                'image_url' => null,
                'is_preset' => true,
            ],
            [
                'id' => 'preset:frosted-story',
                'name' => 'Frosted Story',
                'aspect_ratio' => '9:16',
                'layout_style' => 'frosted_card',
                'bg_color' => '#DCE8F7',
                'fg_color' => '#0F172A',
                'accent_color' => '#2563EB',
                'font_family' => 'Inter, system-ui, sans-serif',
                'overlay_opacity' => 0.20,
                'is_default' => false,
                'image_url' => null,
                'is_preset' => true,
            ],
            [
                'id' => 'preset:warm-paper',
                'name' => 'Warm Paper',
                'aspect_ratio' => '4:5',
                'layout_style' => 'classic',
                'bg_color' => '#FBF5E6',
                'fg_color' => '#1C1917',
                'accent_color' => '#C2410C',
                'font_family' => 'Inter, system-ui, sans-serif',
                'overlay_opacity' => 0.25,
                'is_default' => false,
                'image_url' => null,
                'is_preset' => true,
            ],
        ];
    }

    public function index(Request $request): JsonResponse
    {
        $workspace = $request->user()->currentWorkspace;
        $this->authorize('view', $workspace);

        $saved = CarouselTemplate::query()
            ->where('workspace_id', $workspace->id)
            ->orderByDesc('is_default')
            ->latest()
            ->get()
            ->map(static fn (CarouselTemplate $template): array => $template->toFrontendArray())
            ->values()
            ->all();

        return response()->json([
            'data' => [
                'presets' => self::presets(),
                'templates' => $saved,
            ],
        ]);
    }

    public function store(Request $request): JsonResponse
    {
        $workspace = $request->user()->currentWorkspace;
        $this->authorize('view', $workspace);

        $validated = $request->validate([
            'name' => ['required', 'string', 'max:120'],
            'aspect_ratio' => ['nullable', 'in:9:16,4:5,1:1'],
            'layout_style' => ['nullable', 'in:classic,frosted_card,editorial,full_bleed'],
            'bg_color' => ['nullable', 'regex:/^#[0-9A-Fa-f]{6}$/'],
            'fg_color' => ['nullable', 'regex:/^#[0-9A-Fa-f]{6}$/'],
            'accent_color' => ['nullable', 'regex:/^#[0-9A-Fa-f]{6}$/'],
            'font_family' => ['nullable', 'string', 'max:120'],
            'overlay_opacity' => ['nullable', 'numeric', 'min:0', 'max:0.95'],
            'is_default' => ['nullable', 'boolean'],
            'background_image' => ['nullable', 'file', 'image', 'mimes:png,jpg,jpeg,webp', 'max:10240'],
        ]);

        $imagePath = null;
        if ($request->hasFile('background_image')) {
            $imagePath = $request->file('background_image')?->store(
                "carousel-templates/{$workspace->id}",
                'local',
            );
        }

        $isDefault = (bool) ($validated['is_default'] ?? false);
        if ($isDefault) {
            CarouselTemplate::query()
                ->where('workspace_id', $workspace->id)
                ->update(['is_default' => false]);
        }

        $template = CarouselTemplate::query()->create([
            'workspace_id' => $workspace->id,
            'user_id' => $request->user()->id,
            'name' => trim((string) $validated['name']),
            'aspect_ratio' => (string) ($validated['aspect_ratio'] ?? '9:16'),
            'layout_style' => (string) ($validated['layout_style'] ?? 'classic'),
            'bg_color' => strtoupper((string) ($validated['bg_color'] ?? '#0F172A')),
            'fg_color' => strtoupper((string) ($validated['fg_color'] ?? '#F8FAFC')),
            'accent_color' => strtoupper((string) ($validated['accent_color'] ?? '#38BDF8')),
            'font_family' => (string) ($validated['font_family'] ?? 'Inter, system-ui, sans-serif'),
            'background_image_path' => $imagePath,
            'overlay_opacity' => (float) ($validated['overlay_opacity'] ?? 0.35),
            'is_default' => $isDefault,
        ]);

        return response()->json([
            'data' => $template->toFrontendArray(),
        ], 201);
    }

    public function image(Request $request, CarouselTemplate $template): StreamedResponse
    {
        $workspace = $request->user()->currentWorkspace;
        $this->authorize('view', $workspace);

        abort_unless($template->workspace_id === $workspace->id, 404);
        abort_unless(
            is_string($template->background_image_path)
            && $template->background_image_path !== ''
            && Storage::disk('local')->exists($template->background_image_path),
            404,
        );

        return Storage::disk('local')->response($template->background_image_path, null, [
            'Cache-Control' => 'private, max-age=3600',
        ]);
    }

    public function destroy(Request $request, CarouselTemplate $template): JsonResponse
    {
        $workspace = $request->user()->currentWorkspace;
        $this->authorize('view', $workspace);

        abort_unless($template->workspace_id === $workspace->id, 404);

        if (is_string($template->background_image_path) && $template->background_image_path !== '') {
            Storage::disk('local')->delete($template->background_image_path);
        }

        $template->delete();

        return response()->json(['deleted' => true]);
    }
}
