<?php

declare(strict_types=1);

namespace App\Actions\Goodform;

use App\Models\Workspace;
use Illuminate\Support\Str;

final class LintPostVoice
{
    /** @var list<string> */
    private const array AI_SLOP_PHRASES = [
        'game-changer',
        'game changer',
        'unlock',
        'delve',
        'elevate',
        'in today\'s fast-paced',
        'fast-paced world',
        'dive in',
        'deep dive',
        'tapestry',
        'revolutionize',
        'cutting-edge',
        'seamlessly',
        'synergy',
        'unleash',
        'realm of',
        'testament to',
        'ever-evolving',
    ];

    /**
     * Lint a draft caption against workspace BrandProfile, anti-slop rules, and platform limits.
     *
     * @return array{
     *   score: int,
     *   issues: list<array{severity: 'warn'|'info', code: string, message: string, match?: string}>,
     *   summary: string,
     *   brand_profile_loaded: bool
     * }
     */
    public function lint(
        Workspace $workspace,
        string $content,
        ?string $platform = null,
        ?int $limit = null,
    ): array {
        $text = trim($content);
        $brand = BrandProfile::read($workspace);
        $brandMarkdown = (string) ($brand['markdown'] ?? '');
        $brandConfigured = trim($brandMarkdown) !== '';

        $issues = [];
        $score = 100;
        $lower = Str::lower($text);

        foreach (self::AI_SLOP_PHRASES as $phrase) {
            if (Str::contains($lower, $phrase)) {
                $score -= 12;
                $issues[] = [
                    'severity' => 'warn',
                    'code' => 'ai_slop_phrase',
                    'message' => "Avoid generic AI phrase \"{$phrase}\".",
                    'match' => $phrase,
                ];
            }
        }

        $emDashCount = substr_count($text, '—');
        if ($emDashCount >= 2) {
            $score -= 8;
            $issues[] = [
                'severity' => 'warn',
                'code' => 'excessive_em_dashes',
                'message' => "Found {$emDashCount} em-dashes; prefer crisp sentences.",
            ];
        }

        preg_match_all('/#[\pL\pN_]+/u', $text, $hashtags);
        $hashtagCount = count($hashtags[0] ?? []);
        if ($hashtagCount > 5) {
            $score -= 6;
            $issues[] = [
                'severity' => 'info',
                'code' => 'heavy_hashtags',
                'message' => "{$hashtagCount} hashtags detected; 3–5 targeted tags read cleaner.",
            ];
        }

        if ($limit !== null && $limit > 0) {
            $length = mb_strlen($text, 'UTF-8');
            if ($length > $limit) {
                $score -= 20;
                $over = $length - $limit;
                $issues[] = [
                    'severity' => 'warn',
                    'code' => 'exceeds_platform_limit',
                    'message' => "Exceeds {$platform} limit by {$over} characters ({$length}/{$limit}).",
                ];
            }
        }

        // Check for ungrounded numeric claims without a link or source cue
        if (preg_match('/(?<!\d)\d{2,3}%/', $text) === 1 && ! preg_match('/https?:\/\/|source:|according to/i', $text)) {
            $score -= 6;
            $issues[] = [
                'severity' => 'info',
                'code' => 'ungrounded_stat',
                'message' => 'Contains a percentage claim without a visible source or link.',
            ];
        }

        if (! $brandConfigured) {
            $issues[] = [
                'severity' => 'info',
                'code' => 'no_brand_profile',
                'message' => 'Add a Brand Profile in Brain Studio to enforce workspace-specific voice rules.',
            ];
        }

        $score = max(0, min(100, $score));
        $warnCount = count(array_filter($issues, fn (array $i): bool => $i['severity'] === 'warn'));
        $summary = $warnCount === 0
            ? 'Voice check passed with no anti-slop or limit warnings.'
            : "{$warnCount} voice or limit ".($warnCount === 1 ? 'warning' : 'warnings').' found.';

        return [
            'score' => $score,
            'issues' => $issues,
            'summary' => $summary,
            'brand_profile_loaded' => $brandConfigured,
        ];
    }
}
