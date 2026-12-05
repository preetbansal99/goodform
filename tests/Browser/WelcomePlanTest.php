<?php

declare(strict_types=1);

use App\Enums\User\Goal;
use App\Enums\User\Persona;
use App\Enums\User\PreviousSoftware;
use App\Models\Offer;
use App\Models\User;
use App\Models\Workspace;
use Illuminate\Support\Str;

/**
 * @return list<string>
 */
function welcomePlanTestIdsStartingWith(mixed $page, string $prefix): array
{
    return $page->script(<<<JS
        [...document.querySelectorAll('[data-testid^="{$prefix}"]')].map((element) => element.dataset.testid)
    JS);
}

/**
 * @return list<string>
 */
function welcomePlanFeatureIconClasses(mixed $page, string $labelTestId): array
{
    return $page->script(<<<JS
        [...(document.querySelector('[data-testid="{$labelTestId}"]')?.closest('li')?.querySelector('svg')?.classList ?? [])]
    JS);
}

/**
 * @return list<int>
 */
function welcomePlanFeatureIconWidths(mixed $page, string $listTestId): array
{
    return $page->script(<<<JS
        [...document.querySelectorAll('[data-testid="{$listTestId}"] ul > li > svg')].map((icon) => Math.round(icon.getBoundingClientRect().width))
    JS);
}

function welcomePlanLastFeatureLabelTestId(mixed $page, string $listTestId): ?string
{
    return $page->script(<<<JS
        [...document.querySelectorAll('[data-testid="{$listTestId}"] ul > li')].at(-1)?.querySelector('[data-testid^="plan-feature-label-"]')?.dataset.testid
    JS);
}

/**
 * @return array{scrolls: bool, logoVisible: bool}
 */
function welcomePlanPhoneLayout(mixed $page): array
{
    return $page->script(<<<'JS'
        ({
            scrolls: document.documentElement.scrollHeight > window.innerHeight,
            logoVisible: document.querySelector('[data-testid="plan-card-socials"] [data-testid="app-logo"]')?.getClientRects().length > 0,
        })
    JS);
}

function welcomePlanFocus(mixed $page, string $testId): void
{
    $page->script(<<<JS
        document.querySelector('[data-testid="{$testId}"]').focus()
    JS);
}

function welcomePlanStallRequests(mixed $page): void
{
    $page->script(<<<'JS'
        XMLHttpRequest.prototype.send = function () {};
    JS);
}

/**
 * @return array{spinner: bool, disabled: bool}
 */
function waitForWelcomePlanButtonSpinner(mixed $page, string $testId): array
{
    return $page->script(<<<JS
        (async () => {
            const button = document.querySelector('[data-testid="{$testId}"]');
            for (let i = 0; i < 50; i++) {
                if (button.querySelector('[role="status"]')) return { spinner: true, disabled: button.disabled };
                await new Promise((resolve) => setTimeout(resolve, 50));
            }
            return { spinner: false, disabled: button.disabled };
        })()
    JS);
}

function welcomeOwnerOnPlanStep(): User
{
    $user = User::factory()->create();
    $user->update([
        'persona' => Persona::Agency->value,
        'goals' => [Goal::SaveTime->value],
        'previous_software' => PreviousSoftware::Buffer->value,
    ]);

    $workspace = Workspace::factory()->create([
        'account_id' => $user->account_id,
        'user_id' => $user->id,
    ]);
    $workspace->members()->attach($user->id, membershipPivot('admin'));
    $user->update(['current_workspace_id' => $workspace->id]);

    return $user->fresh();
}

test('the plan step shows the free trial offer, what is included and Goodform branding', function () {
    config(['trypost.self_hosted' => false]);

    $user = welcomeOwnerOnPlanStep();
    $user->account->offers()->attach(Offer::factory()->freeTrial()->create(), ['claimed_at' => now()]);
    $this->actingAs($user);

    $page = visit(route('app.welcome.plan'));

    waitFor($page, '@plan-card-socials');
    waitForWebFonts($page);
    waitFor($page, '[data-testid="plan-card-socials"] [data-testid="app-logo"]');
    waitForWebFonts($page);
    waitFor($page, '@welcome-plan-continue');
    waitForWebFonts($page);

    $page->assertRoute('app.welcome.plan')
        ->assertSee('Activate your account')
        ->assertSee('Connect your channels and schedule your first post today.')
        ->assertMissing('@plan-card-workspaces')
        ->assertSeeIn('@plan-price-socials', 'Free')
        ->assertSeeIn('@plan-price-suffix-socials', 'for 7 days')
        ->assertSeeIn('@plan-price-original-socials', '$19/month')
        ->assertMissing('@plan-price-unit-socials')
        ->assertVisible('@plan-networks-info-socials')
        ->assertSeeIn('@welcome-plan-continue', 'Start free trial')
        ->assertSeeIn('@welcome-plan-terms', 'Then $19/month. Cancel anytime')
        ->assertMissing('@welcome-plan-offer')
        ->assertVisible('@welcome-step-plan')
        ->assertNoJavaScriptErrors();

    $page->assertMissing('@welcome-plan-reviews');

    $features = array_map(
        fn (string $testId): string => Str::after($testId, 'plan-feature-label-socials-'),
        welcomePlanTestIdsStartingWith($page, 'plan-feature-label-socials-'),
    );

    expect(welcomePlanFeatureIconClasses($page, 'plan-feature-label-socials-analytics'))->toContain('tabler-icon-trending-up')
        ->and(welcomePlanFeatureIconClasses($page, 'plan-feature-label-socials-mcp'))->toContain('tabler-icon-settings-ai')
        ->and(welcomePlanFeatureIconWidths($page, 'plan-feature-list-socials'))->each->toBe(20)
        ->and($features)->toBe(['networks_all', 'accounts_unlimited', 'ideas', 'ai', 'calendar', 'analytics', 'mcp', 'repurpose', 'team']);

    $page->assertSeeIn('@plan-feature-label-socials-team', 'Unlimited team members')
        ->assertSeeIn('@plan-feature-label-socials-networks_all', 'All social networks included')
        ->assertSeeIn('@plan-feature-label-socials-analytics', 'Advanced analytics')
        ->assertSeeIn('@plan-feature-label-socials-ideas', 'Content planning')
        ->assertVisible('@plan-feature-info-socials-ideas');
});

test('the plan step shows the full price without an offer, even when a trial offer exists', function () {
    config(['trypost.self_hosted' => false]);
    Offer::factory()->freeTrial()->create();

    $this->actingAs(welcomeOwnerOnPlanStep());

    $page = visit(route('app.welcome.plan'));
    waitFor($page, '@welcome-plan-continue');
    waitForWebFonts($page);

    $page->assertSeeIn('@plan-price-socials', '$19')
        ->assertSeeIn('@plan-price-unit-socials', '/month')
        ->assertMissing('@plan-price-original-socials')
        ->assertMissing('@plan-price-suffix-socials')
        ->assertSeeIn('@welcome-plan-continue', 'Activate my account')
        ->assertSeeIn('@welcome-plan-terms', 'Cancel anytime')
        ->assertDontSee('7 days')
        ->assertNoJavaScriptErrors();

    expect(trim((string) $page->text('@plan-price-socials')))->toBe('$19')
        ->and(trim((string) $page->text('@welcome-plan-terms')))->toBe('Cancel anytime');
});

test('the plan step does not list the workspace limit, so team members close the list', function () {
    config(['trypost.self_hosted' => false]);

    $this->actingAs(welcomeOwnerOnPlanStep());

    $page = visit(route('app.welcome.plan'));
    waitFor($page, '@plan-feature-list-socials');
    waitForWebFonts($page);

    expect(welcomePlanLastFeatureLabelTestId($page, 'plan-feature-list-socials'))->toBe('plan-feature-label-socials-team');

    $page->assertMissing('@plan-highlight-socials')
        ->assertMissing('@plan-workspaces-info-socials')
        ->assertNoJavaScriptErrors();
});

test('the plan card identifies Goodform with the same wave as the workspace', function () {
    config(['trypost.self_hosted' => false]);
    $this->actingAs(welcomeOwnerOnPlanStep());

    $page = visit(route('app.welcome.plan'));
    $logo = '[data-testid="plan-card-socials"] [data-testid="app-logo"]';
    waitFor($page, $logo);

    $page->assertAttribute($logo, 'aria-label', 'Goodform')
        ->assertAttribute($logo.' img', 'src', '/favicon.svg')
        ->assertNoJavaScriptErrors();
});

test('the plan step excludes upstream endorsement links and quotes', function () {
    config(['trypost.self_hosted' => false]);
    $this->actingAs(welcomeOwnerOnPlanStep());

    $page = visit(route('app.welcome.plan'));
    waitFor($page, '@welcome-plan-continue');

    $page->assertMissing('a[href*="/products/trypost/"]')
        ->assertMissing('[data-testid^="welcome-plan-review-"]')
        ->assertNoJavaScriptErrors();
});

test('the plan step fits a phone without scrolling and shows Goodform branding', function () {
    config(['trypost.self_hosted' => false]);

    $this->actingAs(welcomeOwnerOnPlanStep());

    $page = visit(route('app.welcome.plan'))->resize(390, 844);
    waitFor($page, '@plan-card-socials');
    waitForWebFonts($page);

    expect(welcomePlanPhoneLayout($page))->toBe(['scrolls' => false, 'logoVisible' => true]);

    $page->assertVisible('@welcome-plan-continue')
        ->assertNoJavaScriptErrors();
});

test('the feature info opens on a tap or click', function (int $width, int $height) {
    config(['trypost.self_hosted' => false]);

    $this->actingAs(welcomeOwnerOnPlanStep());

    $page = visit(route('app.welcome.plan'))->resize($width, $height);
    waitFor($page, '@plan-feature-info-socials-team');
    waitForWebFonts($page);

    $page->click('@plan-feature-info-socials-team');
    waitFor($page, '@plan-feature-info-socials-team');
    waitForWebFonts($page);

    waitFor($page, '[data-slot="popover-content"]');

    expect(trim((string) $page->text('[data-slot="popover-content"]')))->toStartWith('Invite as many people as you want');

    $page->click('@plan-networks-info-socials');
    waitFor($page, '@plan-networks-socials');
    waitForWebFonts($page);

    $page->assertVisible('@plan-networks-socials')
        ->assertNoJavaScriptErrors();
})->with([
    'desktop' => [1440, 900],
    'phone' => [390, 844],
]);

test('the feature info opens from the keyboard and closes with Escape', function () {
    config(['trypost.self_hosted' => false]);

    $this->actingAs(welcomeOwnerOnPlanStep());

    $page = visit(route('app.welcome.plan'))->resize(1440, 900);
    waitFor($page, '@plan-feature-info-socials-team');
    waitForWebFonts($page);

    welcomePlanFocus($page, 'plan-feature-info-socials-team');
    $page->keys('@plan-feature-info-socials-team', 'Enter');

    waitFor($page, '[data-slot="popover-content"]');
    $page->assertVisible('[data-slot="popover-content"]');

    $page->keys('@plan-feature-info-socials-team', 'Escape');
    waitForGone($page, '[data-slot="popover-content"]');

    $page->assertMissing('[data-slot="popover-content"]');

    $page->assertNoJavaScriptErrors();
});

test('the activate button shows a spinner while checkout opens', function () {
    config(['trypost.self_hosted' => false]);

    $this->actingAs(welcomeOwnerOnPlanStep());

    $page = visit(route('app.welcome.plan'));
    waitFor($page, '@welcome-plan-continue');
    waitForWebFonts($page);

    welcomePlanStallRequests($page);
    $page->click('@welcome-plan-continue');

    expect(waitForWelcomePlanButtonSpinner($page, 'welcome-plan-continue'))->toBe(['spinner' => true, 'disabled' => true]);
});

test('the plan step shows an offer\'s banner and price', function (string $offer, string $name, string $headline, string $price, ?string $unit, string $period) {
    config(['trypost.self_hosted' => false]);

    $user = welcomeOwnerOnPlanStep();
    $user->account->offers()->attach(Offer::factory()->{$offer}()->withBanner()->create(), ['claimed_at' => now()]);
    $this->actingAs($user);

    $page = visit(route('app.welcome.plan'));
    waitFor($page, '@welcome-plan-offer');

    $page->assertSeeIn('@welcome-plan-offer-name', $name)
        ->assertSeeIn('@welcome-plan-offer-headline', $headline)
        ->assertSeeIn('@plan-price-original-socials', '$19/month')
        ->assertSeeIn('@plan-price-socials', $price)
        ->assertSeeIn('@plan-price-suffix-socials', $period)
        ->assertSeeIn('@welcome-plan-continue', 'Activate my account')
        ->assertSeeIn('@welcome-plan-terms', 'Then $19/month. Cancel anytime')
        ->assertNoJavaScriptErrors();

    if ($unit === null) {
        $page->assertMissing('@plan-price-unit-socials');
    } else {
        $page->assertSeeIn('@plan-price-unit-socials', $unit);
    }
})->with([
    'black friday shows its unit' => ['blackFriday', 'Black Friday', '50% off your first 3 months', '$9.50', '/month', 'for your first 3 months'],
    'first month has no unit' => ['firstMonth', 'First month', 'Your first month for $1', '$1', null, 'for your first month'],
]);

test('the plan step keeps an offer\'s price but hides its banner when the offer does not show one', function () {
    config(['trypost.self_hosted' => false]);

    $user = welcomeOwnerOnPlanStep();
    $user->account->offers()->attach(Offer::factory()->blackFriday()->create(['show_banner' => false]), ['claimed_at' => now()]);
    $this->actingAs($user);

    $page = visit(route('app.welcome.plan'));
    waitFor($page, '@plan-price-socials');

    $page->assertMissing('@welcome-plan-offer')
        ->assertSeeIn('@plan-price-socials', '$9.50')
        ->assertNoJavaScriptErrors();
});

test('the plan step shows neither a banner nor an offer price for an offer without copy', function () {
    config(['trypost.self_hosted' => false]);

    $user = welcomeOwnerOnPlanStep();
    $user->account->offers()->attach(Offer::factory()->create(), ['claimed_at' => now()]);
    $this->actingAs($user);

    $page = visit(route('app.welcome.plan'));
    waitFor($page, '@plan-price-socials');

    $page->assertMissing('@welcome-plan-offer')
        ->assertSeeIn('@plan-price-unit-socials', '/month')
        ->assertMissing('@plan-price-original-socials')
        ->assertDontSee('offers.')
        ->assertNoJavaScriptErrors();

    expect(trim((string) $page->text('@plan-price-socials')))->toBe('$19');
});

test('a trial without a card says so under the button', function () {
    config(['trypost.self_hosted' => false]);

    $user = welcomeOwnerOnPlanStep();
    $user->account->offers()->attach(Offer::factory()->freeTrial()->withoutCard()->create(['slug' => 'ft7dnc']), ['claimed_at' => now()]);
    $this->actingAs($user);

    $page = visit(route('app.welcome.plan'));
    waitFor($page, '@welcome-plan-terms');

    $page->assertSeeIn('@plan-price-socials', 'Free')
        ->assertSeeIn('@welcome-plan-continue', 'Start free trial')
        ->assertSeeIn('@welcome-plan-terms', 'No credit card required')
        ->assertDontSee('Cancel anytime')
        ->assertDontSee('Then $19/month')
        ->assertNoJavaScriptErrors();
});
