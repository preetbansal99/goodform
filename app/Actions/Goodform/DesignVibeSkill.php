<?php

declare(strict_types=1);

namespace App\Actions\Goodform;

final class DesignVibeSkill
{
    public const string VIBE_EDITORIAL = 'editorial';

    public const string VIBE_CULT_BRAND = 'cult_brand';

    public const string VIBE_SWISS_GRID = 'swiss_grid';

    public const string VIBE_FROSTED_STORY = 'frosted_story';

    /** @var list<string> */
    public const array VIBES = [
        self::VIBE_EDITORIAL,
        self::VIBE_CULT_BRAND,
        self::VIBE_SWISS_GRID,
        self::VIBE_FROSTED_STORY,
    ];

    /** @var list<string> */
    public const array GLOBAL_ANTI_SLOP = [
        'glowing neon gradients or purple-cyan cyberpunk lighting',
        'floating 3D smartphones, tilted isometric mockups, or callout arrows',
        'any embedded text, letters, numbers, watermarks, UI labels, or logos',
        'generic smiling stock people, corporate handshakes, or uncanny AI faces',
        'busy cluttered collages, stacked rounded SaaS cards, or sparkle icons',
    ];

    /**
     * @var array<string, array{
     *   label: string,
     *   default_palette: array{surface: string, ink: string, accent: string},
     *   camera_and_light: string,
     *   materiality: string,
     *   composition: string,
     *   preset_avoid: list<string>,
     *   bottom_safe_zone_pct: int
     * }>
     */
    private const array PRESETS = [
        self::VIBE_EDITORIAL => [
            'label' => 'Editorial',
            'default_palette' => ['surface' => '#F4EFE6', 'ink' => '#181614', 'accent' => '#B85D3B'],
            'camera_and_light' => 'Natural late-afternoon warm window light, soft architectural shadows, 50mm editorial lens, gentle f/2.8 falloff, subtle 35mm film grain.',
            'materiality' => 'Tactile warm cotton paper, travertine stone, brushed brass, raw linen, matte ceramic.',
            'composition' => 'Reductive Miesian balance with 30% clean negative space and one quiet physical focal subject.',
            'preset_avoid' => ['harsh studio ring-light', 'glossy plastic 3D renders', 'oversaturated HDR'],
            'bottom_safe_zone_pct' => 8,
        ],
        self::VIBE_CULT_BRAND => [
            'label' => 'Cult Brand',
            'default_palette' => ['surface' => '#111214', 'ink' => '#F5F5F4', 'accent' => '#E5E7EB'],
            'camera_and_light' => 'High-contrast directional studio key light, crisp shadow edge, 85mm product framing, deep controlled tonal range.',
            'materiality' => 'Bead-blasted aluminum, matte obsidian, raw concrete plinth, optical glass.',
            'composition' => 'Tight intentional consumer-tech product framing anchored off-center with stark tension and zero decorative clutter.',
            'preset_avoid' => ['floating device mockups', 'soft pastel gradients', 'generic SaaS dashboard frames'],
            'bottom_safe_zone_pct' => 8,
        ],
        self::VIBE_SWISS_GRID => [
            'label' => 'Swiss Grid',
            'default_palette' => ['surface' => '#F5F5F0', 'ink' => '#141414', 'accent' => '#D63E2A'],
            'camera_and_light' => 'Even diffused gallery lighting, crisp geometric cast shadows, orthographic architectural perspective.',
            'materiality' => 'Uncoated cotton poster stock, matte architectural color blocks, clean physical edges.',
            'composition' => 'Strict modular Swiss grid proportions, 35% open negative space, geometric rhythm and asymmetric balance without any letters or text.',
            'preset_avoid' => ['organic messy clutter', 'baked-in poster typography or letters', 'soft airbrushed gradients'],
            'bottom_safe_zone_pct' => 10,
        ],
        self::VIBE_FROSTED_STORY => [
            'label' => 'Frosted Story',
            'default_palette' => ['surface' => '#EEF2F6', 'ink' => '#0F172A', 'accent' => '#3B82F6'],
            'camera_and_light' => 'Calm bright Scandinavian morning daylight, soft atmospheric diffusion, clean specular highlights.',
            'materiality' => 'Translucent frosted acrylic and satin glass planes, soft alabaster, subtle optical depth blur.',
            'composition' => 'Vertical composition anchored in the upper-middle third, leaving the bottom 15% completely unobstructed and calm for native Story stickers.',
            'preset_avoid' => ['dark heavy bottom-third clutter', 'neon glassmorphism glow', 'busy corner badges'],
            'bottom_safe_zone_pct' => 15,
        ],
    ];

    /**
     * @var list<array{key: string, title: string, framing: string, focal: string}>
     */
    private const array ANGLES = [
        [
            'key' => 'hero_object',
            'title' => 'Hero Object',
            'framing' => 'Close-up 3/4 hero shot of a single physical object symbolizing the idea.',
            'focal' => 'Anchor the tactile subject at a rule-of-thirds intersection with generous open margin.',
        ],
        [
            'key' => 'environmental_context',
            'title' => 'Architectural Context',
            'framing' => 'Mid-wide architectural environment shot resting naturally in a real workspace or sunlit interior.',
            'focal' => 'Use architectural lines and natural window shadows to guide the eye across quiet negative space.',
        ],
        [
            'key' => 'overhead_orthogonal',
            'title' => 'Overhead Flat-Lay',
            'framing' => 'Strict 90-degree top-down flat-lay with 2 to 3 curated geometric objects aligned to an invisible grid.',
            'focal' => 'Maintain uniform margins around all objects with crisp parallel shadows.',
        ],
        [
            'key' => 'atmospheric_negative_space',
            'title' => 'Negative Space Study',
            'framing' => 'Minimalist wide-breathing composition where half the frame is calm textured surface and soft light falloff.',
            'focal' => 'Use shadow geometry and subtle tonal shift to carry mood while leaving breathing room for captions or overlays.',
        ],
    ];

    public function normalizeVibe(?string $vibe): string
    {
        $candidate = strtolower(trim((string) $vibe));

        return isset(self::PRESETS[$candidate]) ? $candidate : self::VIBE_EDITORIAL;
    }

    /**
     * Build 1 to 4 distinct anti-slop visual briefs for a post or carousel.
     *
     * @param  array{bg?: string, fg?: string, accent?: string}|null  $themeOverride
     * @return list<array{
     *   index: int,
     *   angle: string,
     *   title: string,
     *   vibe: string,
     *   prompt: string,
     *   palette: array{surface: string, ink: string, accent: string}
     * }>
     */
    public function buildBriefs(
        string $concept,
        string $vibe = self::VIBE_EDITORIAL,
        string $aspectRatio = '4:5',
        int $count = 3,
        ?string $brandMarkdown = null,
        ?array $themeOverride = null,
    ): array {
        $resolvedVibe = $this->normalizeVibe($vibe);
        $preset = self::PRESETS[$resolvedVibe];
        $count = max(1, min(4, $count));
        $palette = $this->resolvePalette($preset['default_palette'], $brandMarkdown, $themeOverride);
        $brandCues = $this->extractBrandCues($brandMarkdown);
        $cleanConcept = $this->sanitizeConcept($concept);

        $briefs = [];
        for ($i = 0; $i < $count; $i++) {
            $angle = self::ANGLES[$i % count(self::ANGLES)];
            $briefs[] = [
                'index' => $i + 1,
                'angle' => $angle['key'],
                'title' => $angle['title'],
                'vibe' => $resolvedVibe,
                'prompt' => $this->compilePrompt(
                    concept: $cleanConcept,
                    preset: $preset,
                    angle: $angle,
                    aspectRatio: $aspectRatio,
                    palette: $palette,
                    brandCues: $brandCues,
                ),
                'palette' => $palette,
            ];
        }

        return $briefs;
    }

    /**
     * Compile a single anti-slop prompt for a specific slide or visual index.
     *
     * @param  array{bg?: string, fg?: string, accent?: string}|null  $themeOverride
     */
    public function compileSinglePrompt(
        string $concept,
        int $angleIndex = 0,
        string $vibe = self::VIBE_EDITORIAL,
        string $aspectRatio = '4:5',
        ?string $brandMarkdown = null,
        ?array $themeOverride = null,
        ?string $characterDescription = null,
        bool $hasTemplateReference = false,
        bool $hasCharacterReference = false,
        bool $renderTextInImage = false,
    ): string {
        $resolvedVibe = $this->normalizeVibe($vibe);
        $preset = self::PRESETS[$resolvedVibe];
        $palette = $this->resolvePalette($preset['default_palette'], $brandMarkdown, $themeOverride);
        $angle = self::ANGLES[$angleIndex % count(self::ANGLES)];

        return $this->compilePrompt(
            concept: $this->sanitizeConcept($concept),
            preset: $preset,
            angle: $angle,
            aspectRatio: $aspectRatio,
            palette: $palette,
            brandCues: $this->extractBrandCues($brandMarkdown),
            characterDescription: $characterDescription,
            hasTemplateReference: $hasTemplateReference,
            hasCharacterReference: $hasCharacterReference,
            renderTextInImage: $renderTextInImage,
        );
    }

    /**
     * Render a crisp, brand-locked, XSS-safe fallback SVG plate when upstream image generation is unavailable.
     *
     * @param  array{surface: string, ink: string, accent: string}  $palette
     */
    public function buildFallbackSvg(
        int $index,
        int $width,
        int $height,
        string $vibe,
        string $angle,
        array $palette,
    ): string {
        $resolvedVibe = $this->normalizeVibe($vibe);
        $surface = $this->sanitizeHex($palette['surface'] ?? '#F4EFE6', '#F4EFE6');
        $ink = $this->sanitizeHex($palette['ink'] ?? '#181614', '#181614');
        $accent = $this->sanitizeHex($palette['accent'] ?? '#B85D3B', '#B85D3B');
        $surface2 = $this->shiftHex($surface, $resolvedVibe === self::VIBE_CULT_BRAND ? 12 : -10);

        $safeBottom = (int) round($height * (self::PRESETS[$resolvedVibe]['bottom_safe_zone_pct'] / 100));
        $drawableH = max(200, $height - $safeBottom);
        $margin = (int) round($width * 0.08);
        $innerW = $width - ($margin * 2);

        $layers = match ($resolvedVibe) {
            self::VIBE_SWISS_GRID => $this->swissGridLayers($width, $drawableH, $margin, $innerW, $ink, $accent, $index),
            self::VIBE_CULT_BRAND => $this->cultBrandLayers($width, $drawableH, $margin, $innerW, $ink, $accent, $index),
            self::VIBE_FROSTED_STORY => $this->frostedStoryLayers($width, $drawableH, $margin, $innerW, $ink, $accent, $index),
            default => $this->editorialLayers($width, $drawableH, $margin, $innerW, $ink, $accent, $index, $angle),
        };

        $svg = <<<SVG
<svg xmlns="http://www.w3.org/2000/svg" width="{$width}" height="{$height}" viewBox="0 0 {$width} {$height}">
  <defs>
    <linearGradient id="surfaceGrad" x1="0%" y1="0%" x2="100%" y2="100%">
      <stop offset="0%" stop-color="{$surface}"/>
      <stop offset="100%" stop-color="{$surface2}"/>
    </linearGradient>
    <radialGradient id="softGlow" cx="50%" cy="50%" r="50%">
      <stop offset="0%" stop-color="{$accent}" stop-opacity="0.22"/>
      <stop offset="100%" stop-color="{$accent}" stop-opacity="0"/>
    </radialGradient>
  </defs>
  <rect width="{$width}" height="{$height}" fill="url(#surfaceGrad)"/>
  {$layers}
</svg>
SVG;

        return 'data:image/svg+xml;base64,'.base64_encode($svg);
    }

    /**
     * @param  array<string, mixed>  $preset
     * @param  array{key: string, title: string, framing: string, focal: string}  $angle
     * @param  array{surface: string, ink: string, accent: string}  $palette
     */
    private function compilePrompt(
        string $concept,
        array $preset,
        array $angle,
        string $aspectRatio,
        array $palette,
        string $brandCues,
        ?string $characterDescription = null,
        bool $hasTemplateReference = false,
        bool $hasCharacterReference = false,
        bool $renderTextInImage = false,
    ): string {
        $globalAvoid = self::GLOBAL_ANTI_SLOP;
        if ($renderTextInImage) {
            $globalAvoid = array_values(array_filter(
                $globalAvoid,
                static fn (string $rule): bool => ! str_contains($rule, 'embedded text'),
            ));
            $globalAvoid[] = 'misspelled words, gibberish letters, extra watermarks, or generic SaaS badges';
        }
        if ($hasCharacterReference || ($characterDescription !== null && trim($characterDescription) !== '')) {
            $globalAvoid = array_values(array_filter(
                $globalAvoid,
                static fn (string $rule): bool => ! str_contains($rule, 'generic smiling stock people'),
            ));
            $globalAvoid[] = 'uncanny AI plastic skin, generic corporate stock grins, or inconsistent character faces';
        }

        $avoid = array_values(array_unique([
            ...$globalAvoid,
            ...$preset['preset_avoid'],
        ]));

        $segments = [
            "ART DIRECTION ({$preset['label']}, {$aspectRatio}): ".($renderTextInImage
                ? "Create a finished, agency-grade social slide illustrating and presenting: \"{$concept}\"."
                : "Visual metaphor for \"{$concept}\"."),
            "FRAMING ({$angle['title']}): {$angle['framing']} {$angle['focal']}",
            "LIGHTING & CAMERA: {$preset['camera_and_light']}",
            "MATERIALITY: {$preset['materiality']}",
            "COMPOSITION: {$preset['composition']}",
            "COLOR PALETTE (3-tone restraint): dominant surface {$palette['surface']}, structural neutral {$palette['ink']}, single restrained accent {$palette['accent']}.",
        ];

        if ($hasTemplateReference) {
            $segments[] = 'TEMPLATE FIDELITY: Reference image 1 is the exact brand template. Preserve its header logo, brand mark placement, background tint, and clean aesthetic. Do not distort, replace, or cover the brand logo.';
        }

        $cleanChar = $characterDescription !== null ? $this->sanitizeConcept($characterDescription) : '';
        if ($hasCharacterReference || $cleanChar !== '') {
            $charRefCue = $hasCharacterReference
                ? ($hasTemplateReference ? 'Reference image 2 is the brand character. ' : 'Reference image 1 is the brand character. ')
                : '';
            $charTextCue = $cleanChar !== '' ? "Character specification: {$cleanChar}. " : '';
            $segments[] = "CHARACTER CONSISTENCY: {$charRefCue}{$charTextCue}Keep the exact same character identity, proportions, outfit, and style across slides, posed naturally for this slide's story.";
        }

        if ($renderTextInImage) {
            $segments[] = "TYPOGRAPHY & LAYOUT: Render ONLY this exact headline/copy cleanly with crisp Swiss/editorial hierarchy, high legibility, generous margins, and zero typos: \"{$concept}\". Never cover the top brand logo or the character's face.";
        }

        if ($brandCues !== '') {
            $segments[] = "BRAND CONTEXT: {$brandCues}";
        }

        if ($preset['bottom_safe_zone_pct'] >= 15 || $aspectRatio === '9:16') {
            $segments[] = 'SAFE ZONE: Keep the top 14% clear for brand header/Story chrome and the bottom 15% visually calm and unobstructed for native Story UI.';
        }

        $segments[] = 'STRICTLY AVOID: '.implode('; ', $avoid).'.';

        return implode("\n", $segments);
    }

    /**
     * @param  array{surface: string, ink: string, accent: string}  $defaults
     * @param  array{bg?: string, fg?: string, accent?: string}|null  $themeOverride
     * @return array{surface: string, ink: string, accent: string}
     */
    private function resolvePalette(array $defaults, ?string $brandMarkdown, ?array $themeOverride): array
    {
        if (is_array($themeOverride)) {
            return [
                'surface' => $this->sanitizeHex($themeOverride['bg'] ?? $defaults['surface'], $defaults['surface']),
                'ink' => $this->sanitizeHex($themeOverride['fg'] ?? $defaults['ink'], $defaults['ink']),
                'accent' => $this->sanitizeHex($themeOverride['accent'] ?? $defaults['accent'], $defaults['accent']),
            ];
        }

        if (is_string($brandMarkdown) && $brandMarkdown !== '') {
            preg_match_all('/#[0-9A-Fa-f]{6}\b/', $brandMarkdown, $matches);
            $hexes = array_values(array_unique(array_map('strtoupper', $matches[0] ?? [])));
            if (count($hexes) >= 2) {
                return [
                    'surface' => $hexes[0],
                    'ink' => $hexes[1],
                    'accent' => $hexes[2] ?? $defaults['accent'],
                ];
            }
            if (count($hexes) === 1) {
                return [
                    'surface' => $defaults['surface'],
                    'ink' => $defaults['ink'],
                    'accent' => $hexes[0],
                ];
            }
        }

        return $defaults;
    }

    private function extractBrandCues(?string $brandMarkdown): string
    {
        if (! is_string($brandMarkdown) || trim($brandMarkdown) === '') {
            return '';
        }

        $lines = preg_split('/\R+/', $brandMarkdown) ?: [];
        $kept = [];
        foreach ($lines as $line) {
            $clean = trim(preg_replace('/^[#>*\-\s]+/', '', $line) ?? '');
            if ($clean === '' || mb_strlen($clean) < 4) {
                continue;
            }
            $kept[] = $clean;
            if (count($kept) >= 4) {
                break;
            }
        }

        return mb_substr(implode(' | ', $kept), 0, 260);
    }

    private function sanitizeConcept(string $concept): string
    {
        $clean = preg_replace('/[\x00-\x1F\x7F]+/u', ' ', $concept) ?? '';
        $clean = trim(preg_replace('/\s+/u', ' ', $clean) ?? '');

        return $clean !== '' ? mb_substr($clean, 0, 240) : 'Minimal editorial social story visual';
    }

    private function sanitizeHex(mixed $value, string $fallback): string
    {
        $hex = strtoupper(trim((string) $value));

        return preg_match('/^#[0-9A-F]{6}$/', $hex) === 1 ? $hex : $fallback;
    }

    private function shiftHex(string $hex, int $delta): string
    {
        $raw = ltrim($this->sanitizeHex($hex, '#181614'), '#');
        $r = max(0, min(255, hexdec(substr($raw, 0, 2)) + $delta));
        $g = max(0, min(255, hexdec(substr($raw, 2, 2)) + $delta));
        $b = max(0, min(255, hexdec(substr($raw, 4, 2)) + $delta));

        return sprintf('#%02X%02X%02X', $r, $g, $b);
    }

    private function editorialLayers(int $w, int $h, int $m, int $innerW, string $ink, string $accent, int $index, string $angle): string
    {
        $cx = (int) round($w * ($index % 2 === 0 ? 0.68 : 0.34));
        $cy = (int) round($h * (0.34 + (($index * 9) % 24) / 100));
        $r = (int) round($w * 0.38);
        $archW = (int) round($innerW * 0.56);
        $archH = (int) round($h * 0.44);
        $archX = $index % 2 === 0 ? $m : ($w - $m - $archW);
        $archY = (int) round($h * 0.16);
        $rx = $angle === 'overhead_orthogonal' ? 0 : (int) round($archW / 2);

        return "<circle cx=\"{$cx}\" cy=\"{$cy}\" r=\"{$r}\" fill=\"url(#softGlow)\"/>"
            ."<rect x=\"{$archX}\" y=\"{$archY}\" width=\"{$archW}\" height=\"{$archH}\" rx=\"{$rx}\" fill=\"none\" stroke=\"{$ink}\" stroke-opacity=\"0.16\" stroke-width=\"2\"/>"
            ."<line x1=\"{$m}\" y1=\"{$h}\" x2=\"".($w - $m)."\" y2=\"{$h}\" stroke=\"{$ink}\" stroke-opacity=\"0.14\" stroke-width=\"1.5\"/>"
            ."<rect x=\"{$m}\" y=\"{$m}\" width=\"72\" height=\"4\" fill=\"{$accent}\" fill-opacity=\"0.85\"/>";
    }

    private function cultBrandLayers(int $w, int $h, int $m, int $innerW, string $ink, string $accent, int $index): string
    {
        $blockW = (int) round($innerW * 0.62);
        $blockH = (int) round($h * 0.42);
        $bx = $index % 2 === 0 ? $m : ($w - $m - $blockW);
        $by = (int) round($h * 0.22);
        $ruleY = $by + $blockH + 36;

        return "<rect x=\"{$bx}\" y=\"{$by}\" width=\"{$blockW}\" height=\"{$blockH}\" fill=\"{$ink}\" fill-opacity=\"0.07\" stroke=\"{$ink}\" stroke-opacity=\"0.22\" stroke-width=\"2\"/>"
            ."<line x1=\"{$m}\" y1=\"{$ruleY}\" x2=\"".($w - $m)."\" y2=\"{$ruleY}\" stroke=\"{$accent}\" stroke-opacity=\"0.45\" stroke-width=\"2\"/>"
            ."<circle cx=\"".($w - $m - 24)."\" cy=\"".($m + 24)."\" r=\"10\" fill=\"{$accent}\" fill-opacity=\"0.8\"/>";
    }

    private function swissGridLayers(int $w, int $h, int $m, int $innerW, string $ink, string $accent, int $index): string
    {
        $lines = '';
        $cols = 4;
        $colW = (int) round($innerW / $cols);
        for ($c = 0; $c <= $cols; $c++) {
            $x = $m + ($c * $colW);
            $lines .= "<line x1=\"{$x}\" y1=\"{$m}\" x2=\"{$x}\" y2=\"{$h}\" stroke=\"{$ink}\" stroke-opacity=\"0.10\" stroke-width=\"1\"/>";
        }
        $rows = 5;
        $rowH = (int) round(($h - $m) / $rows);
        for ($r = 0; $r <= $rows; $r++) {
            $y = $m + ($r * $rowH);
            $lines .= "<line x1=\"{$m}\" y1=\"{$y}\" x2=\"".($w - $m)."\" y2=\"{$y}\" stroke=\"{$ink}\" stroke-opacity=\"0.10\" stroke-width=\"1\"/>";
        }
        $accentX = $m + (($index % 2) * $colW);
        $accentY = $m + ($rowH);
        $accentW = $colW * 2;
        $accentH = $rowH;

        return $lines
            ."<rect x=\"{$accentX}\" y=\"{$accentY}\" width=\"{$accentW}\" height=\"{$accentH}\" fill=\"{$accent}\" fill-opacity=\"0.22\"/>"
            ."<rect x=\"{$accentX}\" y=\"{$accentY}\" width=\"{$accentW}\" height=\"6\" fill=\"{$accent}\" fill-opacity=\"0.85\"/>";
    }

    private function frostedStoryLayers(int $w, int $h, int $m, int $innerW, string $ink, string $accent, int $index): string
    {
        $paneH = (int) round($h * 0.48);
        $paneY = (int) round($h * 0.14);
        $orbX = (int) round($w * ($index % 2 === 0 ? 0.30 : 0.72));
        $orbY = (int) round($h * 0.28);
        $orbR = (int) round($w * 0.44);

        return "<circle cx=\"{$orbX}\" cy=\"{$orbY}\" r=\"{$orbR}\" fill=\"url(#softGlow)\"/>"
            ."<rect x=\"{$m}\" y=\"{$paneY}\" width=\"{$innerW}\" height=\"{$paneH}\" rx=\"36\" fill=\"#FFFFFF\" fill-opacity=\"0.42\" stroke=\"{$ink}\" stroke-opacity=\"0.10\" stroke-width=\"1.5\"/>"
            ."<line x1=\"".($m + 48)."\" y1=\"".($paneY + 56)."\" x2=\"".($m + 180)."\" y2=\"".($paneY + 56)."\" stroke=\"{$accent}\" stroke-opacity=\"0.7\" stroke-width=\"5\" stroke-linecap=\"round\"/>";
    }
}
