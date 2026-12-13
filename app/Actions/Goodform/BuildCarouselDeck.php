<?php

declare(strict_types=1);

namespace App\Actions\Goodform;

use App\Models\Workspace;

final class BuildCarouselDeck
{
    /**
     * Build a structured brand-kit carousel deck (4:5 or 1:1) from a topic or source text.
     *
     * @param  list<string>  $points
     * @return array{
     *   title: string,
     *   aspect_ratio: string,
     *   theme: array{bg: string, fg: string, accent: string, font: string},
     *   slides: list<array{index: int, kind: string, headline: string, body: string, stat: ?string}>
     * }
     */
    public function build(
        Workspace $workspace,
        string $topic,
        array $points = [],
        string $cta = 'Save this breakdown and follow for more.',
        string $aspectRatio = '4:5',
    ): array {
        $aspectRatio = in_array($aspectRatio, ['4:5', '1:1'], true) ? $aspectRatio : '4:5';
        $profile = BrandProfile::read($workspace);
        $markdown = (string) ($profile['markdown'] ?? '');

        preg_match_all('/#(?:[0-9a-fA-F]{6})\b/', $markdown, $colorMatches);
        $colors = array_values(array_unique(array_map('strtoupper', $colorMatches[0] ?? [])));

        $theme = [
            'bg' => $colors[0] ?? '#0F172A',
            'fg' => $colors[1] ?? '#F8FAFC',
            'accent' => $colors[2] ?? '#38BDF8',
            'font' => 'Inter, system-ui, sans-serif',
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

        return [
            'title' => trim($topic),
            'aspect_ratio' => $aspectRatio,
            'theme' => $theme,
            'slides' => $slides,
        ];
    }

    /**
     * Render a print-ready standalone HTML document (one slide per page for LinkedIn PDF or PNG screenshot export).
     *
     * @param  array{title: string, aspect_ratio: string, theme: array{bg: string, fg: string, accent: string, font: string}, slides: list<array{index: int, kind: string, headline: string, body: string, stat: ?string}>}  $deck
     */
    public function renderHtml(array $deck): string
    {
        $bg = htmlspecialchars($deck['theme']['bg'], ENT_QUOTES, 'UTF-8');
        $fg = htmlspecialchars($deck['theme']['fg'], ENT_QUOTES, 'UTF-8');
        $accent = htmlspecialchars($deck['theme']['accent'], ENT_QUOTES, 'UTF-8');
        $font = htmlspecialchars($deck['theme']['font'], ENT_QUOTES, 'UTF-8');
        $title = htmlspecialchars($deck['title'], ENT_QUOTES, 'UTF-8');
        $height = $deck['aspect_ratio'] === '1:1' ? '1080px' : '1350px';

        $cards = '';
        $total = count($deck['slides']);
        foreach ($deck['slides'] as $slide) {
            $headline = htmlspecialchars($slide['headline'], ENT_QUOTES, 'UTF-8');
            $body = htmlspecialchars($slide['body'], ENT_QUOTES, 'UTF-8');
            $index = (int) $slide['index'];
            $cards .= <<<HTML
<section class="slide">
  <div class="meta">{$index} / {$total}</div>
  <h1>{$headline}</h1>
  <p>{$body}</p>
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
  .slide { width: 1080px; height: {$height}; box-sizing: border-box; padding: 96px; background: {$bg}; color: {$fg}; display: flex; flex-direction: column; justify-content: center; page-break-after: always; border-bottom: 12px solid {$accent}; }
  .meta { font-size: 24px; letter-spacing: 0.12em; color: {$accent}; margin-bottom: 32px; text-transform: uppercase; }
  h1 { font-size: 64px; line-height: 1.1; margin: 0 0 32px 0; }
  p { font-size: 36px; line-height: 1.45; margin: 0; opacity: 0.9; }
</style>
</head>
<body>
{$cards}
</body>
</html>
HTML;
    }
}
