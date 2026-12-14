<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\Goodform;

use App\Actions\Goodform\BrandProfile;
use App\Actions\Goodform\BuildCarouselDeck;
use App\Actions\Goodform\DesignVibeSkill;
use App\Actions\Goodform\ExportCarouselPdf;
use App\Actions\Goodform\GenerateSlideImages;
use App\Http\Controllers\Api\Controller;
use App\Models\CarouselTemplate;
use App\Services\ChatGptPlan;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;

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
            'aspect_ratio' => ['nullable', 'in:9:16,4:5,1:1'],
            'template_id' => ['nullable', 'string', 'max:64'],
            'auto_generate_images' => ['nullable', 'boolean'],
        ]);

        $template = $this->resolveTemplate($workspace->id, $validated['template_id'] ?? null);

        $deck = $builder->build(
            workspace: $workspace,
            topic: $validated['topic'],
            points: (array) ($validated['points'] ?? []),
            cta: (string) ($validated['cta'] ?? 'Save this breakdown and follow for more.'),
            aspectRatio: (string) ($validated['aspect_ratio'] ?? ($template?->aspect_ratio ?? '4:5')),
            template: $template,
            autoGenerateImages: (bool) ($validated['auto_generate_images'] ?? false),
        );

        return response()->json(['data' => $deck]);
    }

    public function generateImages(Request $request, GenerateSlideImages $generator): JsonResponse
    {
        $workspace = $request->user()->currentWorkspace;
        $this->authorize('view', $workspace);

        $validated = $request->validate([
            'topic' => ['nullable', 'string', 'max:200'],
            'aspect_ratio' => ['nullable', 'in:9:16,4:5,1:1'],
            'vibe' => ['nullable', 'in:editorial,cult_brand,swiss_grid,frosted_story'],
            'render_mode' => ['nullable', 'in:full_ai_slide,background_only'],
            'template_id' => ['nullable', 'string', 'max:64'],
            'template_image_data_uri' => ['nullable', 'string', 'max:11000000'],
            'character_image_data_uri' => ['nullable', 'string', 'max:11000000'],
            'character_description' => ['nullable', 'string', 'max:400'],
            'theme' => ['nullable', 'array'],
            'theme.bg' => ['nullable', 'regex:/^#[0-9A-Fa-f]{6}$/'],
            'theme.fg' => ['nullable', 'regex:/^#[0-9A-Fa-f]{6}$/'],
            'theme.accent' => ['nullable', 'regex:/^#[0-9A-Fa-f]{6}$/'],
            'slides' => ['required', 'array', 'min:1', 'max:12'],
        ]);

        $normalizedSlides = [];
        foreach ($validated['slides'] as $idx => $item) {
            if (is_string($item)) {
                $normalizedSlides[] = [
                    'index' => $idx + 1,
                    'kind' => $idx === 0 ? 'cover' : 'body',
                    'headline' => $item,
                    'body' => $item,
                ];
            } elseif (is_array($item)) {
                $normalizedSlides[] = [
                    'index' => (int) ($item['index'] ?? ($idx + 1)),
                    'kind' => (string) ($item['kind'] ?? ($idx === 0 ? 'cover' : 'body')),
                    'headline' => (string) ($item['headline'] ?? ''),
                    'body' => (string) ($item['body'] ?? ($item['text'] ?? '')),
                ];
            }
        }

        $theme = [
            'bg' => (string) ($validated['theme']['bg'] ?? '#0F172A'),
            'fg' => (string) ($validated['theme']['fg'] ?? '#F8FAFC'),
            'accent' => (string) ($validated['theme']['accent'] ?? '#38BDF8'),
        ];

        $referenceImages = [];
        $hasTemplateReference = false;
        $hasCharacterReference = false;

        $templateUri = is_string($validated['template_image_data_uri'] ?? null)
            ? trim($validated['template_image_data_uri'])
            : '';
        if ($templateUri === '' && ! empty($validated['template_id'])) {
            $template = $this->resolveTemplate($workspace->id, $validated['template_id']);
            if ($template !== null) {
                $templateUri = $this->readTemplateAsDataUri($template) ?? '';
            }
        }
        if ($templateUri !== '' && str_starts_with($templateUri, 'data:image/')) {
            $referenceImages[] = $templateUri;
            $hasTemplateReference = true;
        }

        $characterUri = is_string($validated['character_image_data_uri'] ?? null)
            ? trim($validated['character_image_data_uri'])
            : '';
        if ($characterUri !== '' && str_starts_with($characterUri, 'data:image/')) {
            $referenceImages[] = $characterUri;
            $hasCharacterReference = true;
        }

        $connection = app(ChatGptPlan::class)->connection($workspace->id, $request->user()->id);
        $brand = BrandProfile::read($workspace);
        $vibe = (string) ($validated['vibe'] ?? DesignVibeSkill::VIBE_EDITORIAL);
        $renderMode = (string) ($validated['render_mode'] ?? 'background_only');

        $images = $generator->generateForSlides(
            slides: $normalizedSlides,
            theme: $theme,
            aspectRatio: (string) ($validated['aspect_ratio'] ?? '9:16'),
            allowNetwork: true,
            topic: (string) ($validated['topic'] ?? ''),
            connection: $connection,
            vibe: $vibe,
            brandMarkdown: is_string($brand['markdown'] ?? null) ? $brand['markdown'] : null,
            referenceImages: $referenceImages,
            characterDescription: $validated['character_description'] ?? null,
            hasTemplateReference: $hasTemplateReference,
            hasCharacterReference: $hasCharacterReference,
            renderTextInImage: $renderMode === 'full_ai_slide',
        );

        $sources = collect($images)->pluck('image_source')->unique()->values()->all();
        $provider = in_array('chatgpt', $sources, true)
            ? 'chatgpt'
            : (in_array('openai', $sources, true) ? 'openai' : 'svg');

        return response()->json([
            'data' => [
                'provider' => $provider,
                'render_mode' => $renderMode,
                'images' => $images,
            ],
        ]);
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
            'aspect_ratio' => ['nullable', 'in:9:16,4:5,1:1'],
            'template_id' => ['nullable', 'string', 'max:64'],
            'auto_generate_images' => ['nullable', 'boolean'],
        ]);

        $template = $this->resolveTemplate($workspace->id, $validated['template_id'] ?? null);

        $deck = $builder->build(
            workspace: $workspace,
            topic: $validated['topic'],
            points: (array) ($validated['points'] ?? []),
            cta: (string) ($validated['cta'] ?? 'Save this breakdown and follow for more.'),
            aspectRatio: (string) ($validated['aspect_ratio'] ?? ($template?->aspect_ratio ?? '4:5')),
            template: $template,
            autoGenerateImages: (bool) ($validated['auto_generate_images'] ?? false),
        );

        return response($builder->renderHtml($deck), 200, [
            'Content-Type' => 'text/html; charset=UTF-8',
        ]);
    }

    public function exportPdf(
        Request $request,
        BuildCarouselDeck $builder,
        ExportCarouselPdf $exporter,
    ): JsonResponse {
        $workspace = $request->user()->currentWorkspace;
        $this->authorize('view', $workspace);

        $validated = $request->validate([
            'topic' => ['required', 'string', 'max:200'],
            'points' => ['nullable', 'array', 'max:8'],
            'points.*' => ['string', 'max:400'],
            'cta' => ['nullable', 'string', 'max:200'],
            'aspect_ratio' => ['nullable', 'in:9:16,4:5,1:1'],
            'template_id' => ['nullable', 'string', 'max:64'],
            'auto_generate_images' => ['nullable', 'boolean'],
        ]);

        $template = $this->resolveTemplate($workspace->id, $validated['template_id'] ?? null);

        $deck = $builder->build(
            workspace: $workspace,
            topic: $validated['topic'],
            points: (array) ($validated['points'] ?? []),
            cta: (string) ($validated['cta'] ?? 'Save this breakdown and follow for more.'),
            aspectRatio: (string) ($validated['aspect_ratio'] ?? ($template?->aspect_ratio ?? '4:5')),
            template: $template,
            autoGenerateImages: (bool) ($validated['auto_generate_images'] ?? false),
        );

        return response()->json([
            'data' => $exporter->export($deck),
        ]);
    }

    private function resolveTemplate(string $workspaceId, ?string $templateId): ?CarouselTemplate
    {
        if (! is_string($templateId) || $templateId === '' || ! Str::isUuid($templateId)) {
            return null;
        }

        return CarouselTemplate::query()
            ->where('workspace_id', $workspaceId)
            ->find($templateId);
    }

    private function readTemplateAsDataUri(CarouselTemplate $template): ?string
    {
        $path = $template->background_image_path;
        if (! is_string($path) || $path === '' || ! Storage::disk('local')->exists($path)) {
            return null;
        }

        $bytes = Storage::disk('local')->get($path);
        if (! is_string($bytes) || $bytes === '' || strlen($bytes) > 8 * 1024 * 1024) {
            return null;
        }

        $finfo = new \finfo(FILEINFO_MIME_TYPE);
        $mime = (string) $finfo->buffer($bytes);
        if (! in_array($mime, ['image/png', 'image/jpeg', 'image/webp'], true)) {
            return null;
        }

        return 'data:'.$mime.';base64,'.base64_encode($bytes);
    }
}
