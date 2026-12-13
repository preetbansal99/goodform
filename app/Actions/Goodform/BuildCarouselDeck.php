<?php

declare(strict_types=1);

namespace App\Actions\Goodform;

use App\Models\CarouselTemplate;
use App\Models\Workspace;

final class BuildCarouselDeck
{
    public function __construct(
        private readonly ?GenerateSlideImages $imageGenerator = null,
    ) {}

    /**
     * Build a structured brand-kit carousel deck (9:16, 4:5, or 1:1) from a topic or source text.
     *
     * @param  list<string>  $points
     * @return array{
     *   title: string,
     *   aspect_ratio: string,
     *   dimensions: array{width: int, height: int},
     *   layout_style: string,
     *   theme: array{bg: string, fg: string, accent: string, font: string},
     *   template: ?array<string, mixed>,
     *   slides: list<array{
     *     index: int,
     *     kind: string,
     *     headline: string,
     *     body: string,
     *     stat: ?string,
     *     image_data_uri?: string,
     *     image_source?: string,
     *     image_prompt?: string
     *   }>
     * }
     */
    public function build(
        Workspace $workspace,
        string $topic,
        array $points = [],
        string $cta = 'Save this breakdown and follow for more.',
        string $aspectRatio = '4:5',
        ?CarouselTemplate $template = null,
        bool $autoGenerateImages = false,
        bool $allowNetwork = true,
    ): array {
        $aspectRatio = in_array($aspectRatio, ['9:16', '4:5', '1:1'], true) ? $aspectRatio : '4:5';
        $profile = BrandProfile::read($workspace);
        $markdown = (string) ($profile['markdown'] ?? '');

        preg_match_all('/#(?:[0-9a-fA-F]{6})\b/', $markdown, $colorMatches);
        $colors = array_values(array_unique(array_map('strtoupper', $colorMatches[0] ?? [])));

        $bg = $template?->bg_color ?: ($colors[0] ?? '#0F172A');
        $fg = $template?->fg_color ?: ($colors[1] ?? '#F8FAFC');
        $accent = $template?->accent_color ?: ($colors[2] ?? '#38BDF8');
        $font = $template?->font_family ?: 'Inter, system-ui, sans-serif';
        $layoutStyle = $template?->layout_style ?: 'classic';

        $fg = $this->ensureReadableContrast($bg, $fg);

        $theme = [
            'bg' => strtoupper($bg),
            'fg' => strtoupper($fg),
            'accent' => strtoupper($accent),
            'font' => $font,
        ];

        $cleanPoints = array_values(array_filter(array_map(
            static fn (mixed $item): string => trim((string) $item),
            $points,
        ), static fn (string $line): bool => $line !== ''));

        if ($cleanPoints === []) {
            $cleanPoints = [
                "Why {$topic} matters right now",
                'The 3-step repeatable workflow',
                'Common mistake to avoid',
                'Concrete result & takeaway',
            ];
        }

        $slides = [[
            'index' => 1,
            'kind' => 'cover',
            'headline' => trim($topic),
            'body' => 'Swipe for the concise breakdown →',
            'stat' => null,
        ]];

        foreach (array_slice($cleanPoints, 0, 8) as $idx => $point) {
            $slides[] = [
                'index' => $idx + 2,
                'kind' => 'body',
                'headline' => sprintf('%02d. %s', $idx + 1, mb_substr($point, 0, 72)),
                'body' => $point,
                'stat' => null,
            ];
        }

        $slides[] = [
            'index' => count($slides) + 1,
            'kind' => 'cta',
            'headline' => 'Next Step',
            'body' => trim($cta) !== '' ? trim($cta) : 'Save and share with your team.',
            'stat' => null,
        ];

        if ($autoGenerateImages) {
            $generator = $this->imageGenerator ?? new GenerateSlideImages;
            $generated = $generator->generateForSlides(
                slides: $slides,
                theme: $theme,
                aspectRatio: $aspectRatio,
                allowNetwork: $allowNetwork,
                topic: trim($topic),
            );

            $byIndex = [];
            foreach ($generated as $item) {
                $byIndex[(int) $item['index']] = $item;
            }

            foreach ($slides as $i => $slide) {
                $match = $byIndex[(int) $slide['index']] ?? null;
                if ($match !== null) {
                    $slides[$i]['image_data_uri'] = $match['image_data_uri'];
                    $slides[$i]['image_source'] = $match['image_source'];
                    $slides[$i]['image_prompt'] = $match['prompt'];
                }
            }
        }

        $dimensions = match ($aspectRatio) {
            '9:16' => ['width' => 1080, 'height' => 1920],
            '1:1' => ['width' => 1080, 'height' => 1080],
            default => ['width' => 1080, 'height' => 1350],
        };

        return [
            'title' => trim($topic),
            'aspect_ratio' => $aspectRatio,
            'dimensions' => $dimensions,
            'layout_style' => $layoutStyle,
            'theme' => $theme,
            'template' => $template?->toFrontendArray(),
            'slides' => $slides,
        ];
    }

    /**
     * Ensure WCAG AA (>= 4.5:1) contrast between background and foreground hex colors.
     */
    public function ensureReadableContrast(string $bgHex, string $fgHex): string
    {
        $bg = $this->normalizeHex($bgHex, '#0F172A');
        $fg = $this->normalizeHex($fgHex, '#F8FAFC');

        if ($this->contrastRatio($bg, $fg) >= 4.5) {
            return $fg;
        }

        $dark = '#0F172A';
        $light = '#F8FAFC';

        return $this->contrastRatio($bg, $dark) >= $this->contrastRatio($bg, $light) ? $dark : $light;
    }

    /**
     * Render a print-ready standalone HTML document (one slide per page for Instagram/Story or LinkedIn PDF export).
     *
     * @param  array<string, mixed>  $deck
     */
    public function renderHtml(array $deck): string
    {
        $bg = htmlspecialchars((string) ($deck['theme']['bg'] ?? '#0F172A'), ENT_QUOTES, 'UTF-8');
        $fg = htmlspecialchars((string) ($deck['theme']['fg'] ?? '#F8FAFC'), ENT_QUOTES, 'UTF-8');
        $accent = htmlspecialchars((string) ($deck['theme']['accent'] ?? '#38BDF8'), ENT_QUOTES, 'UTF-8');
        $font = htmlspecialchars((string) ($deck['theme']['font'] ?? 'Inter, system-ui, sans-serif'), ENT_QUOTES, 'UTF-8');
        $title = htmlspecialchars((string) ($deck['title'] ?? 'Carousel'), ENT_QUOTES, 'UTF-8');
        $ratio = (string) ($deck['aspect_ratio'] ?? '4:5');
        $layoutStyle = (string) ($deck['layout_style'] ?? 'classic');

        $height = match ($ratio) {
            '9:16' => '1920px',
            '1:1' => '1080px',
            default => '1350px',
        };
        $padding = $ratio === '9:16' ? '220px 84px 280px 84px' : '96px';

        $templateBgUrl = is_array($deck['template'] ?? null) ? ($deck['template']['image_url'] ?? null) : null;
        $overlayOpacity = is_array($deck['template'] ?? null) ? (float) ($deck['template']['overlay_opacity'] ?? 0.35) : 0.35;

        $cards = '';
        $slides = (array) ($deck['slides'] ?? []);
        $total = count($slides);

        foreach ($slides as $slide) {
            $headline = htmlspecialchars((string) ($slide['headline'] ?? ''), ENT_QUOTES, 'UTF-8');
            $body = htmlspecialchars((string) ($slide['body'] ?? ''), ENT_QUOTES, 'UTF-8');
            $index = (int) ($slide['index'] ?? 1);
            $bgImage = $slide['image_data_uri'] ?? $templateBgUrl;

            $bgStyle = '';
            $scrim = '';
            if (is_string($bgImage) && $bgImage !== '') {
                $safeImg = htmlspecialchars($bgImage, ENT_QUOTES, 'UTF-8');
                $bgStyle = "background-image: url('{$safeImg}'); background-size: cover; background-position: center;";
                $scrim = "<div class=\"scrim\" style=\"opacity: {$overlayOpacity};\"></div>";
            }

            $contentClass = $layoutStyle === 'frosted_card' ? 'content frosted' : 'content';
            $cards .= <<<HTML
<section class="slide" style="{$bgStyle}">
  {$scrim}
  <div class="{$contentClass}">
    <div class="meta">{$index} / {$total}</div>
    <h1>{$headline}</h1>
    <p>{$body}</p>
  </div>
</section>
HTML;
        }

        return <<<HTML
<!doctype html>
<html lang="en">
<head>
<meta charset="utf-8" />
<title>{$title}</title>
<style>
  @page { size: 1080px {$height}; margin: 0; }
  body { margin: 0; font-family: {$font}; background: #020617; }
  .slide { position: relative; width: 1080px; height: {$height}; box-sizing: border-box; padding: {$padding}; background-color: {$bg}; color: {$fg}; display: flex; flex-direction: column; justify-content: center; page-break-after: always; border-bottom: 12px solid {$accent}; overflow: hidden; }
  .scrim { position: absolute; inset: 0; background: #020617; pointer-events: none; }
  .content { position: relative; z-index: 1; }
  .content.frosted { background: rgba(255, 255, 255, 0.85); color: #0F172A; padding: 64px; border-radius: 36px; box-shadow: 0 24px 60px rgba(15, 23, 42, 0.25); }
  .meta { font-size: 24px; letter-spacing: 0.12em; color: {$accent}; margin-bottom: 32px; text-transform: uppercase; font-weight: 600; }
  h1 { font-size: 64px; line-height: 1.1; margin: 0 0 32px 0; }
  p { font-size: 36px; line-height: 1.45; margin: 0; opacity: 0.92; }
</style>
</head>
<body>
{$cards}
</body>
</html>
HTML;
    }

    private function normalizeHex(string $hex, string $fallback): string
    {
        $hex = strtoupper(trim($hex));

        return preg_match('/^#[0-9A-F]{6}$/', $hex) === 1 ? $hex : $fallback;
    }

    private function contrastRatio(string $hex1, string $hex2): float
    {
        $l1 = $this->relativeLuminance($hex1);
        $l2 = $this->relativeLuminance($hex2);

        return (max($l1, $l2) + 0.05) / (min($l1, $l2) + 0.05);
    }

    private function relativeLuminance(string $hex): float
    {
        $hex = ltrim($hex, '#');
        $channels = [
            hexdec(substr($hex, 0, 2)) / 255,
            hexdec(substr($hex, 2, 2)) / 255,
            hexdec(substr($hex, 4, 2)) / 255,
        ];

        $lin = array_map(static function (float $c): float {
            return $c <= 0.03928 ? $c / 12.92 : (($c + 0.055) / 1.055) ** 2.4;
        }, $channels);

        return 0.2126 * $lin[0] + 0.7152 * $lin[1] + 0.0722 * $lin[2];
    }
}
