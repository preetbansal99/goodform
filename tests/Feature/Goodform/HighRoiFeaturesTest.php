<?php

declare(strict_types=1);

use App\Actions\Goodform\BrandProfile;
use App\Actions\Goodform\LintPostVoice;
use App\Actions\Goodform\PublicTrendDesk;
use App\Actions\Goodform\WorkspaceTrendMatches;
use App\Models\DmAutomationRule;
use App\Models\Workspace;
use App\Services\Goodform\TrendSource;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;

uses(RefreshDatabase::class);

it('lints draft captions for AI slop, em-dashes, ungrounded stats, and platform limits', function (): void {
    $workspace = Workspace::factory()->create();
    $linter = new LintPostVoice;

    $sloppy = $linter->lint(
        workspace: $workspace,
        content: 'Unlock this game-changer — delve into synergy — elevate your 95% growth #a #b #c #d #e #f',
        platform: 'x',
        limit: 50,
    );

    expect($sloppy['score'])->toBeLessThan(65)
        ->and($sloppy['brand_profile_loaded'])->toBeFalse()
        ->and(collect($sloppy['issues'])->pluck('code')->all())
        ->toContain('ai_slop_phrase', 'excessive_em_dashes', 'heavy_hashtags', 'exceeds_platform_limit', 'ungrounded_stat', 'no_brand_profile');

    $clean = $linter->lint(
        workspace: $workspace,
        content: 'We shipped batch client approvals today. Fewer tabs, faster sign-off.',
        platform: 'linkedin',
        limit: 3000,
    );

    expect($clean['score'])->toBe(100)
        ->and(collect($clean['issues'])->where('severity', 'warn')->count())->toBe(0);
});

it('evaluates rule-level DM approval state and deterministic digest', function (): void {
    $rule = new DmAutomationRule([
        'platform' => 'instagram',
        'trigger_event' => 'comment',
        'keywords' => ['pricing', 'demo'],
        'reply_template' => 'Here is the link.',
        'hourly_cap' => 10,
        'approval_mode' => DmAutomationRule::APPROVAL_PER_DM,
        'approved_at' => null,
    ]);
    $rule->id = '00000000-0000-0000-0000-000000000001';

    expect($rule->isRuleApproved())->toBeFalse();

    $digestBefore = $rule->ruleDigest();

    $rule->approval_mode = DmAutomationRule::APPROVAL_RULE_APPROVED;
    expect($rule->isRuleApproved())->toBeFalse();

    $rule->approved_at = now();
    expect($rule->isRuleApproved())->toBeTrue()
        ->and($rule->ruleDigest())->toBe($digestBefore);

    $rule->reply_template = 'Updated reply';
    expect($rule->ruleDigest())->not->toBe($digestBefore);
});

it('exposes fetched_at and health_status in PublicTrendDesk snapshot', function (): void {
    Cache::forget('goodform:public-trend-desk:v1');

    $desk = app(PublicTrendDesk::class);

    $empty = $desk->snapshot();
    expect($empty)->toHaveKeys(['checked_at', 'fetched_at', 'health_status', 'sources'])
        ->and($empty['health_status'])->toBe('degraded')
        ->and($empty['fetched_at'])->toBeNull();

    $source = collect(TrendSource::cases())->first(fn (TrendSource $s): bool => $s->isConfigured());
    if ($source !== null) {
        $now = now()->getTimestamp();
        Cache::put('goodform:public-trend-desk:v1', [
            'checked_at' => $now,
            'sources' => [
                $source->value => [
                    'scope' => $source->scope(),
                    'observed_at' => $now,
                    'items' => [
                        ['id' => '1', 'title' => 'AI design systems', 'url' => 'https://example.com', 'category' => 'design', 'metrics' => []],
                    ],
                    'partial' => false,
                    'issue' => null,
                    'retry_at' => 0,
                ],
            ],
        ], 3600);

        $fresh = $desk->snapshot();
        expect($fresh['health_status'])->toBe('fresh')
            ->and($fresh['fetched_at'])->not->toBeNull();
    }
});

it('matches trend signals against workspace BrandProfile keywords', function (): void {
    $workspace = Workspace::factory()->create();

    BrandProfile::update(
        $workspace,
        "# Studio\nWe build editorial carousels and typography systems for founders.\n",
    );

    $items = [
        ['id' => '1', 'title' => 'How editorial typography lifts retention', 'category' => 'design'],
        ['id' => '2', 'title' => 'Sourdough bread hydration guide', 'category' => 'cooking'],
    ];

    $matches = WorkspaceTrendMatches::find($workspace, $items);

    expect($matches)->toHaveCount(1)
        ->and($matches[0]['id'])->toBe('1');
});
