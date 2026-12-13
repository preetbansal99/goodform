<?php

declare(strict_types=1);

namespace App\Actions\Goodform;

use App\Models\Workspace;
use App\Services\Http\SafeHttpFetcher;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

final class ExtractBrandProfile
{
    /**
     * SSRF-safe brand profile extraction from a public URL or social handle.
     * Falls back deterministically when offline or when fetch is skipped.
     *
     * @return array{
     *   source: string,
     *   fetched_live: bool,
     *   brand_markdown: string,
     *   brand_kit: array{
     *     brand_name: string,
     *     tagline: string,
     *     colors: list<string>,
     *     fonts: list<string>,
     *     voice_rules: list<string>,
     *     pillars: list<string>
     *   },
     *   applied: bool
     * }
     */
    public function handle(
        Workspace $workspace,
        ?string $url = null,
        ?string $handle = null,
        bool $apply = false,
        bool $allowNetwork = true,
    ): array {
        $normalizedUrl = $this->normalizeTarget($url, $handle);
        $this->assertSsrfSafe($normalizedUrl);

        $html = null;
        $fetchedLive = false;

        if ($allowNetwork && filled($url)) {
            try {
                $response = app(SafeHttpFetcher::class)->get($normalizedUrl);

                if ($response->successful()) {
                    $html = substr($response->body(), 0, 200_000);
                    $fetchedLive = true;
                }
            } catch (\Throwable) {
                $html = null;
            }
        }

        $parsed = $html !== null
            ? $this->parseHtml($normalizedUrl, $html)
            : $this->deterministicFallback($normalizedUrl, $handle);

        $markdown = $this->renderMarkdown($parsed, $normalizedUrl);

        if ($apply) {
            BrandProfile::update($workspace, $markdown);
        }

        return [
            'source' => $normalizedUrl,
            'fetched_live' => $fetchedLive,
            'brand_markdown' => $markdown,
            'brand_kit' => $parsed,
            'applied' => $apply,
        ];
    }

    private function normalizeTarget(?string $url, ?string $handle): string
    {
        $url = trim((string) $url);
        $handle = ltrim(trim((string) $handle), '@');

        if ($url === '' && $handle === '') {
            throw ValidationException::withMessages([
                'url' => 'Provide either a public website URL or a social handle.',
            ]);
        }

        if ($url !== '') {
            if (! preg_match('#^https?://#i', $url)) {
                $url = 'https://'.$url;
            }

            return $url;
        }

        return 'https://'.Str::slug($handle, '').'.com';
    }

    private function assertSsrfSafe(string $url): void
    {
        $parts = parse_url($url);

        if (! is_array($parts)) {
            throw ValidationException::withMessages(['url' => 'Invalid URL format.']);
        }

        $scheme = strtolower((string) ($parts['scheme'] ?? ''));
        $host = strtolower((string) ($parts['host'] ?? ''));

        if (! in_array($scheme, ['http', 'https'], true) || $host === '') {
            throw ValidationException::withMessages(['url' => 'Only http and https public URLs are allowed.']);
        }

        if (isset($parts['user']) || isset($parts['pass'])) {
            throw ValidationException::withMessages(['url' => 'URLs with embedded credentials are not allowed.']);
        }

        $blockedHosts = ['localhost', '127.0.0.1', '::1', '0.0.0.0', '169.254.169.254', 'metadata.google.internal'];
        if (in_array($host, $blockedHosts, true) || str_ends_with($host, '.local') || str_ends_with($host, '.internal')) {
            throw ValidationException::withMessages(['url' => 'Private or metadata hosts are blocked.']);
        }

        if (filter_var($host, FILTER_VALIDATE_IP) !== false) {
            $isPublic = filter_var($host, FILTER_VALIDATE_IP, FILTER_FLAG_NO_PRIV_RANGE | FILTER_FLAG_NO_RES_RANGE) !== false;
            if (! $isPublic) {
                throw ValidationException::withMessages(['url' => 'Private or reserved IP addresses are blocked.']);
            }
        }
    }

    /**
     * @return array{brand_name: string, tagline: string, colors: list<string>, fonts: list<string>, voice_rules: list<string>, pillars: list<string>}
     */
    private function parseHtml(string $url, string $html): array
    {
        $host = (string) parse_url($url, PHP_URL_HOST);
        $brandName = Str::title(str_replace(['www.', '.com', '.io', '.co', '.ai'], '', $host));

        if (preg_match('/<title[^>]*>(.*?)<\/title>/is', $html, $titleMatch)) {
            $cleanTitle = trim(html_entity_decode(strip_tags($titleMatch[1]), ENT_QUOTES | ENT_HTML5));
            if ($cleanTitle !== '') {
                $brandName = Str::limit(explode('|', explode(' - ', $cleanTitle)[0])[0], 80, '');
            }
        }

        $tagline = 'Clear, high-signal product and creator storytelling.';
        if (preg_match('/<meta[^>]+name=["\']description["\'][^>]+content=["\']([^"\']+)["\']/is', $html, $descMatch)) {
            $tagline = trim(html_entity_decode($descMatch[1], ENT_QUOTES | ENT_HTML5));
        }

        preg_match_all('/#(?:[0-9a-fA-F]{6})\b/', $html, $colorMatches);
        $colors = array_values(array_unique(array_map('strtoupper', $colorMatches[0] ?? [])));
        $colors = array_slice($colors, 0, 4);
        if ($colors === []) {
            $colors = ['#111827', '#F9FAFB', '#2563EB'];
        }

        preg_match_all('/<h[12][^>]*>(.*?)<\/h[12]>/is', $html, $headingMatches);
        $pillars = [];
        foreach (array_slice($headingMatches[1] ?? [], 0, 4) as $rawHeading) {
            $heading = trim(preg_replace('/\s+/', ' ', html_entity_decode(strip_tags($rawHeading), ENT_QUOTES | ENT_HTML5)) ?? '');
            if ($heading !== '' && mb_strlen($heading) <= 120) {
                $pillars[] = $heading;
            }
        }
        if ($pillars === []) {
            $pillars = ['Product craft & behind-the-scenes', 'Customer proof & outcomes', 'Actionable how-to playbooks'];
        }

        return [
            'brand_name' => trim($brandName) !== '' ? trim($brandName) : 'Workspace Brand',
            'tagline' => $tagline,
            'colors' => $colors,
            'fonts' => ['Inter', 'Newsreader'],
            'voice_rules' => [
                'Lead with concrete specifics, numbers, and real examples.',
                'Write like a sharp peer; avoid generic AI hype and filler openers.',
                'Keep every post focused on one clear takeaway and one CTA.',
            ],
            'pillars' => $pillars,
        ];
    }

    /**
     * @return array{brand_name: string, tagline: string, colors: list<string>, fonts: list<string>, voice_rules: list<string>, pillars: list<string>}
     */
    private function deterministicFallback(string $url, ?string $handle): array
    {
        $host = (string) parse_url($url, PHP_URL_HOST);
        $raw = $handle ? ltrim($handle, '@') : str_replace(['www.', '.com', '.io', '.co', '.ai'], '', $host);
        $brandName = Str::title(str_replace(['-', '_', '.'], ' ', $raw));

        return [
            'brand_name' => trim($brandName) !== '' ? trim($brandName) : 'Workspace Brand',
            'tagline' => "Official social presence for {$brandName}.",
            'colors' => ['#111827', '#FFFFFF', '#2563EB'],
            'fonts' => ['Inter', 'Geist'],
            'voice_rules' => [
                'Lead with concrete insights and clear hooks.',
                'Avoid corporate jargon, clickbait, and empty hype.',
                'End with a specific question or actionable next step.',
            ],
            'pillars' => [
                'Product updates & craft',
                'Educational breakdowns',
                'Community proof & workflows',
            ],
        ];
    }

    /**
     * @param  array{brand_name: string, tagline: string, colors: list<string>, fonts: list<string>, voice_rules: list<string>, pillars: list<string>}  $kit
     */
    private function renderMarkdown(array $kit, string $source): string
    {
        $voice = implode("\n", array_map(static fn (string $rule): string => "- {$rule}", $kit['voice_rules']));
        $pillars = implode("\n", array_map(static fn (string $pillar): string => "- {$pillar}", $kit['pillars']));
        $colors = implode(', ', $kit['colors']);
        $fonts = implode(', ', $kit['fonts']);

        return <<<MD
# {$kit['brand_name']} — Brand Profile

**Source:** {$source}
**Positioning:** {$kit['tagline']}

## Brand Kit
- **Palette:** {$colors}
- **Typography:** {$fonts}

## Voice & Style Rules
{$voice}

## Content Pillars
{$pillars}
MD;
    }
}
