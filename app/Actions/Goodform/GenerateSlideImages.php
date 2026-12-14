<?php

declare(strict_types=1);

namespace App\Actions\Goodform;

use App\Models\GoodformChatGptConnection;
use App\Services\ChatGptPlan;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;

final class GenerateSlideImages
{
    public function __construct(
        private readonly DesignVibeSkill $vibeSkill = new DesignVibeSkill,
    ) {}

    /**
     * Generate anti-slop visuals for a post (1 to 4 distinct angles) via ChatGPT Plan OAuth,
     * falling back to OpenAI API key or brand-locked editorial SVG plates.
     *
     * @return array{
     *   vibe: string,
     *   aspect_ratio: string,
     *   provider: string,
     *   images: list<array{
     *     id: string,
     *     index: int,
     *     title: string,
     *     angle: string,
     *     prompt: string,
     *     image_data_uri: string,
     *     image_source: string,
     *     width: int,
     *     height: int,
     *     filename: string
     *   }>
     * }
     */
    public function generateForPost(
        string $concept,
        string $vibe = DesignVibeSkill::VIBE_EDITORIAL,
        string $aspectRatio = '4:5',
        int $count = 3,
        ?GoodformChatGptConnection $connection = null,
        ?string $brandMarkdown = null,
        bool $allowNetwork = true,
    ): array {
        [$width, $height] = $this->dimensionsFor($aspectRatio);
        $resolvedVibe = $this->vibeSkill->normalizeVibe($vibe);
        $briefs = $this->vibeSkill->buildBriefs(
            concept: $concept,
            vibe: $resolvedVibe,
            aspectRatio: $aspectRatio,
            count: $count,
            brandMarkdown: $brandMarkdown,
        );

        $apiKey = $this->resolveOpenAiKey();
        $openAiSize = ChatGptPlan::mapImageSize($aspectRatio);
        $aspectSlug = str_replace(':', 'x', $aspectRatio);

        $images = [];
        $providersUsed = [];

        foreach ($briefs as $brief) {
            $resolved = $this->resolveVisualDataUri(
                prompt: $brief['prompt'],
                aspectRatio: $aspectRatio,
                openAiSize: $openAiSize,
                connection: $connection,
                apiKey: $apiKey,
                allowNetwork: $allowNetwork,
            );

            $dataUri = $resolved['data_uri'] ?? $this->vibeSkill->buildFallbackSvg(
                index: $brief['index'],
                width: $width,
                height: $height,
                vibe: $resolvedVibe,
                angle: $brief['angle'],
                palette: $brief['palette'],
            );
            $source = $resolved['source'] ?? 'svg';
            $providersUsed[$source] = true;

            $images[] = [
                'id' => 'vis_'.strtolower((string) Str::ulid()),
                'index' => $brief['index'],
                'title' => $brief['title'],
                'angle' => $brief['angle'],
                'prompt' => $brief['prompt'],
                'image_data_uri' => $dataUri,
                'image_source' => $source,
                'width' => $width,
                'height' => $height,
                'filename' => sprintf('goodform-%s-%s-%d.png', $resolvedVibe, $aspectSlug, $brief['index']),
            ];
        }

        $primaryProvider = isset($providersUsed['chatgpt'])
            ? 'chatgpt'
            : (isset($providersUsed['openai']) ? 'openai' : 'svg');

        return [
            'vibe' => $resolvedVibe,
            'aspect_ratio' => $aspectRatio,
            'provider' => $primaryProvider,
            'images' => $images,
        ];
    }

    /**
     * Generate background or complete AI visuals for each slide in a carousel/story deck.
     * Uses ChatGPT Plan OAuth when connected, then OpenAI API key, otherwise
     * falls back deterministically to crisp brand-locked SVG artwork.
     *
     * @param  list<array{index: int, kind?: string, headline?: string, body?: string}>  $slides
     * @param  array{bg: string, fg: string, accent: string, font?: string}  $theme
     * @param  list<string>  $referenceImages
     * @return list<array{index: int, prompt: string, image_data_uri: string, image_source: string, width: int, height: int}>
     */
    public function generateForSlides(
        array $slides,
        array $theme,
        string $aspectRatio = '9:16',
        bool $allowNetwork = true,
        string $topic = '',
        ?GoodformChatGptConnection $connection = null,
        string $vibe = DesignVibeSkill::VIBE_EDITORIAL,
        ?string $brandMarkdown = null,
        array $referenceImages = [],
        ?string $characterDescription = null,
        bool $hasTemplateReference = false,
        bool $hasCharacterReference = false,
        bool $renderTextInImage = false,
    ): array {
        [$width, $height] = $this->dimensionsFor($aspectRatio);
        $resolvedVibe = $this->vibeSkill->normalizeVibe($vibe);
        $palette = [
            'surface' => $this->normalizeHex((string) ($theme['bg'] ?? '#0F172A'), '#0F172A'),
            'ink' => $this->normalizeHex((string) ($theme['fg'] ?? '#F8FAFC'), '#F8FAFC'),
            'accent' => $this->normalizeHex((string) ($theme['accent'] ?? '#38BDF8'), '#38BDF8'),
        ];

        $apiKey = $this->resolveOpenAiKey();
        $openAiSize = ChatGptPlan::mapImageSize($aspectRatio);

        $results = [];
        foreach ($slides as $i => $slide) {
            $index = (int) ($slide['index'] ?? ($i + 1));
            $headline = trim((string) ($slide['headline'] ?? ''));
            $body = trim((string) ($slide['body'] ?? ''));
            $subject = $headline !== '' ? $headline : ($body !== '' ? $body : $topic);

            $prompt = $this->vibeSkill->compileSinglePrompt(
                concept: $subject,
                angleIndex: $i,
                vibe: $resolvedVibe,
                aspectRatio: $aspectRatio,
                brandMarkdown: $brandMarkdown,
                themeOverride: $theme,
                characterDescription: $characterDescription,
                hasTemplateReference: $hasTemplateReference,
                hasCharacterReference: $hasCharacterReference,
                renderTextInImage: $renderTextInImage,
            );

            $resolved = ($allowNetwork && $i < 6)
                ? $this->resolveVisualDataUri(
                    prompt: $prompt,
                    aspectRatio: $aspectRatio,
                    openAiSize: $openAiSize,
                    connection: $connection,
                    apiKey: $apiKey,
                    allowNetwork: true,
                    referenceImages: $referenceImages,
                )
                : null;

            $dataUri = $resolved['data_uri'] ?? $this->vibeSkill->buildFallbackSvg(
                index: $index,
                width: $width,
                height: $height,
                vibe: $resolvedVibe,
                angle: $i % 2 === 0 ? 'hero_object' : 'overhead_orthogonal',
                palette: $palette,
            );
            $source = $resolved['source'] ?? 'svg';

            $results[] = [
                'index' => $index,
                'prompt' => $prompt,
                'image_data_uri' => $dataUri,
                'image_source' => $source,
                'width' => $width,
                'height' => $height,
            ];
        }

        return $results;
    }

    /**
     * @return array{0: int, 1: int}
     */
    public function dimensionsFor(string $aspectRatio): array
    {
        return match ($aspectRatio) {
            '9:16' => [1080, 1920],
            '1:1' => [1080, 1080],
            default => [1080, 1350],
        };
    }

    /**
     * @param  list<string>  $referenceImages
     * @return array{data_uri: string, source: string}|null
     */
    private function resolveVisualDataUri(
        string $prompt,
        string $aspectRatio,
        string $openAiSize,
        ?GoodformChatGptConnection $connection,
        ?string $apiKey,
        bool $allowNetwork,
        array $referenceImages = [],
    ): ?array {
        if (! $allowNetwork) {
            return null;
        }

        if ($connection !== null && $connection->canGenerate()) {
            $clientId = is_string($connection->registration['client_id'] ?? null)
                ? $connection->registration['client_id']
                : '';
            if ($clientId !== '') {
                $viaChatGpt = app(ChatGptPlan::class)->generateImage(
                    connection: $connection,
                    expectedClient: $clientId,
                    prompt: $prompt,
                    aspectRatio: $aspectRatio,
                    quality: 'medium',
                    referenceImages: $referenceImages,
                );
                if ($viaChatGpt !== null) {
                    return [
                        'data_uri' => $viaChatGpt['data_uri'],
                        'source' => 'chatgpt',
                    ];
                }
            }
        }

        if ($apiKey !== null) {
            $viaOpenAi = $this->tryOpenAiImage($apiKey, $prompt, $openAiSize, $referenceImages);
            if ($viaOpenAi !== null) {
                return [
                    'data_uri' => $viaOpenAi,
                    'source' => 'openai',
                ];
            }
        }

        return null;
    }

    private function resolveOpenAiKey(): ?string
    {
        $candidates = [
            config('services.openai.key'),
            config('ai.providers.openai.key'),
        ];

        foreach ($candidates as $candidate) {
            if (is_string($candidate) && trim($candidate) !== '') {
                return trim($candidate);
            }
        }

        return null;
    }

    /** @param list<string> $referenceImages */
    private function tryOpenAiImage(string $apiKey, string $prompt, string $size, array $referenceImages = []): ?string
    {
        try {
            if ($referenceImages !== []) {
                $pending = Http::withToken($apiKey)->timeout(65);
                $attached = 0;
                foreach (array_slice($referenceImages, 0, 2) as $idx => $uri) {
                    if (preg_match('/^data:(image\/(?:png|jpeg|webp));base64,([A-Za-z0-9+\/=]+)$/', trim($uri), $m) !== 1) {
                        continue;
                    }
                    $bytes = base64_decode($m[2], true);
                    if ($bytes === false || $bytes === '') {
                        continue;
                    }
                    $ext = $m[1] === 'image/jpeg' ? 'jpg' : ($m[1] === 'image/webp' ? 'webp' : 'png');
                    $pending = $pending->attach('image[]', $bytes, "ref-{$idx}.{$ext}", ['Content-Type' => $m[1]]);
                    $attached++;
                }

                if ($attached > 0) {
                    $editRes = $pending->post('https://api.openai.com/v1/images/edits', [
                        'model' => 'gpt-image-1',
                        'prompt' => $prompt,
                        'size' => $size,
                        'quality' => 'medium',
                    ]);
                    if ($editRes->successful()) {
                        $b64 = $editRes->json('data.0.b64_json');
                        if (is_string($b64) && $b64 !== '') {
                            return 'data:image/png;base64,'.$b64;
                        }
                    }
                }
            }

            $response = Http::withToken($apiKey)
                ->timeout(45)
                ->post('https://api.openai.com/v1/images/generations', [
                    'model' => 'gpt-image-1',
                    'prompt' => $prompt,
                    'size' => $size,
                    'quality' => 'medium',
                    'output_format' => 'png',
                ]);

            if (! $response->successful()) {
                return null;
            }

            $b64 = $response->json('data.0.b64_json');
            if (is_string($b64) && $b64 !== '') {
                return 'data:image/png;base64,'.$b64;
            }
        } catch (\Throwable) {
            return null;
        }

        return null;
    }

    private function normalizeHex(string $hex, string $fallback): string
    {
        $hex = strtoupper(trim($hex));

        return preg_match('/^#[0-9A-F]{6}$/', $hex) === 1 ? $hex : $fallback;
    }
}
