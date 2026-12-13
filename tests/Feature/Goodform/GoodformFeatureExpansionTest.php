<?php

declare(strict_types=1);

use App\Actions\Analytics\BuildAnalyticsDiagnostics;
use App\Actions\Analytics\EvaluateLearningCohort;
use App\Actions\Goodform\BuildCarouselDeck;
use App\Actions\Goodform\CalculatePostingStreak;
use App\Actions\Goodform\EvaluateAutoPlugs;
use App\Actions\Goodform\EvaluateDmAutomation;
use App\Actions\Goodform\ExtractBrandProfile;
use App\Actions\Goodform\ImportBulkCsvPosts;
use App\Actions\Goodform\LearnFromEditDiff;
use App\Actions\Post\Approval\IssueReviewToken;
use App\Actions\Post\Approval\RecordExternalGuestApproval;
use App\AgentNative\ActionRegistry;
use App\AgentNative\ApprovalBotDispatcher;
use App\AgentNative\RecipeCompiler;
use App\Enums\Post\Status as PostStatus;
use App\Enums\SocialAccount\Platform;
use App\Models\ApprovalStage;
use App\Models\DmAutomationRule;
use App\Models\InboxConversation;
use App\Models\Post;
use App\Models\PostAutoPlug;
use App\Models\SocialAccount;
use App\Models\User;
use App\Models\Workspace;
use App\Support\PlatformNativeOptions;
use App\Support\PostApproval;
use App\Support\UtmTagger;
use Illuminate\Validation\ValidationException;

it('registers all 11 Agent-Native Shared Actions in ActionRegistry', function () {
    $registry = app(ActionRegistry::class);

    expect($registry->all())->toHaveCount(11)
        ->and($registry->has('configure-auto-plug'))->toBeTrue()
        ->and($registry->has('extract-brand-profile'))->toBeTrue()
        ->and($registry->has('generate-carousel-deck'))->toBeTrue()
        ->and($registry->has('create-agent-recipe'))->toBeTrue()
        ->and($registry->has('get-best-time-heatmap'))->toBeTrue();
});

it('evaluates milestone auto-plugs and flags X external link surcharge', function () {
    $user = User::factory()->create();
    $workspace = Workspace::factory()->create(['user_id' => $user->id]);

    $post = Post::factory()->create([
        'workspace_id' => $workspace->id,
        'user_id' => $user->id,
        'content' => 'Read the full guide here https://example.com/blog',
        'platform' => Platform::X,
        'status' => PostStatus::Published,
        'published_at' => now()->subMinutes(45),
    ]);

    PostAutoPlug::create([
        'workspace_id' => $workspace->id,
        'post_id' => $post->id,
        'trigger_type' => 'milestone',
        'metric' => 'likes',
        'threshold' => 50,
        'body' => 'Grab the checklist: https://example.com/checklist',
        'enabled' => true,
        'status' => 'pending',
    ]);

    $evaluator = app(EvaluateAutoPlugs::class);
    $eval = $evaluator->evaluate($post, ['likes' => 64]);
    $warning = $evaluator->inspectXUrlCostWarning('x', (string) $post->content);

    expect($eval)->toHaveCount(1)
        ->and($eval[0]['should_trigger'])->toBeTrue()
        ->and($warning['has_warning'])->toBeTrue()
        ->and($warning['estimated_api_surcharge_usd'])->toBe(0.200);
});

it('extracts deterministic offline brand profile and applies it', function () {
    $user = User::factory()->create();
    $workspace = Workspace::factory()->create(['user_id' => $user->id]);

    $result = app(ExtractBrandProfile::class)->handle(
        workspace: $workspace,
        handle: '@goodform',
        apply: true,
        allowNetwork: false,
    );

    expect($result['applied'])->toBeTrue()
        ->and($result['brand_markdown'])->toContain('Goodform')
        ->and($result['brand_kit']['colors'])->not->toBeEmpty();
});

it('binds external guest approval link to PostApproval digest and rejects stale edits', function () {
    $user = User::factory()->create();
    $workspace = Workspace::factory()->create(['user_id' => $user->id]);

    $post = Post::factory()->create([
        'workspace_id' => $workspace->id,
        'user_id' => $user->id,
        'content' => 'Original client draft copy',
        'platform' => Platform::LinkedIn,
        'status' => PostStatus::PendingApproval,
        'review_revision' => 1,
    ]);

    $stage = ApprovalStage::create([
        'workspace_id' => $workspace->id,
        'post_id' => $post->id,
        'stage_order' => 1,
        'label' => 'Client Sign-Off',
        'approver_type' => 'external_guest',
        'status' => 'pending',
    ]);

    $issued = app(IssueReviewToken::class)->handle($post, $user, $stage, 'Alex Client');
    $recorder = app(RecordExternalGuestApproval::class);

    $post->update(['content' => 'Mutated post copy after link issued']);

    expect(fn () => $recorder->decide($issued['plain_token'], 'approved'))
        ->toThrow(ValidationException::class);

    $fresh = app(IssueReviewToken::class)->handle($post->fresh(), $user, $stage, 'Alex Client');
    $outcome = $recorder->decide($fresh['plain_token'], 'approved');

    expect($outcome['all_stages_approved'])->toBeTrue()
        ->and(PostApproval::hasApproval($post->fresh()))->toBeTrue();
});

it('enforces Meta private-reply cap and TikTok DM geo-block', function () {
    $user = User::factory()->create();
    $workspace = Workspace::factory()->create(['user_id' => $user->id]);

    DmAutomationRule::create([
        'workspace_id' => $workspace->id,
        'name' => 'Guide Keyword',
        'platform' => 'instagram',
        'trigger_event' => 'comment_keyword',
        'keywords' => ['GUIDE'],
        'reply_template' => 'Here is the link!',
        'hourly_cap' => 250,
        'require_human_approval' => true,
        'active' => true,
    ]);

    $evaluator = app(EvaluateDmAutomation::class);

    $tiktokConvo = InboxConversation::create([
        'workspace_id' => $workspace->id,
        'platform' => 'tiktok',
        'channel_type' => 'dm',
        'external_thread_id' => 'tt-1',
        'last_inbound_at' => now(),
    ]);

    $ttEval = $evaluator->evaluate($workspace, $tiktokConvo, 'GUIDE please', 'US');
    expect($ttEval['allowed'])->toBeFalse()
        ->and($ttEval['policy_reason'])->toContain('geo-restricted');

    $igConvo = InboxConversation::create([
        'workspace_id' => $workspace->id,
        'platform' => 'instagram',
        'channel_type' => 'comment',
        'external_thread_id' => 'ig-1',
        'last_inbound_at' => now(),
        'private_reply_sent' => false,
    ]);

    $igEval = $evaluator->evaluate($workspace, $igConvo, 'Send me the GUIDE!');
    expect($igEval['allowed'])->toBeTrue()
        ->and($igEval['requires_human_approval'])->toBeTrue();
});

it('verifies HMAC signature and PostApproval digest on out-of-band Slack callbacks', function () {
    $user = User::factory()->create();
    $workspace = Workspace::factory()->create(['user_id' => $user->id]);

    $post = Post::factory()->create([
        'workspace_id' => $workspace->id,
        'user_id' => $user->id,
        'content' => 'Slack approval test copy',
        'platform' => Platform::LinkedIn,
        'status' => PostStatus::PendingApproval,
        'review_revision' => 1,
    ]);

    $dispatcher = app(ApprovalBotDispatcher::class);
    $card = $dispatcher->buildCard($post, 'slack');

    expect(fn () => $dispatcher->handleCallback($card['opaque_approval_id'], 'approved', str_repeat('0', 64)))
        ->toThrow(ValidationException::class);

    $result = $dispatcher->handleCallback($card['opaque_approval_id'], 'approved', $card['signature'], '@preet');
    expect($result['decision'])->toBe('approved')
        ->and(PostApproval::hasApproval($post->fresh()))->toBeTrue();
});

it('covers Carousel, Platform Parity, Recipe Compiler, Diagnostics, UTM, OAuth Watchdog and Bulk CSV', function () {
    $user = User::factory()->create();
    $workspace = Workspace::factory()->create(['user_id' => $user->id]);

    $deck = app(BuildCarouselDeck::class)->build($workspace, 'Why Goodform Wins', ['Point A', 'Point B']);
    expect($deck['slides'])->toHaveCount(4)
        ->and(app(BuildCarouselDeck::class)->renderHtml($deck))->toContain('Why Goodform Wins');

    $igOpts = PlatformNativeOptions::validateAndNormalize('instagram', ['trial_reel' => true, 'collaborators' => ['@alice']]);
    expect($igOpts['normalized']['grid_aspect_ratio'])->toBe('3:4')
        ->and($igOpts['normalized']['trial_reel'])->toBeTrue();

    $compiler = app(RecipeCompiler::class);
    expect(fn () => $compiler->compile('Every Monday auto_publish a thread'))
        ->toThrow(ValidationException::class);
    $compiled = $compiler->compile('Whenever a new blog RSS item drops, draft a carousel for review');
    expect($compiled['trigger_event'])->toBe('rss_new_item')
        ->and($compiled['require_human_review'])->toBeTrue();

    $diag = app(BuildAnalyticsDiagnostics::class);
    $matrix = $diag->hookVsHoldMatrix([
        ['id' => 'v1', 'title' => 'Reel 1', 'hook_3s_rate' => 0.78, 'hold_15s_rate' => 0.42],
        ['id' => 'v2', 'title' => 'Reel 2', 'hook_3s_rate' => 0.75, 'hold_15s_rate' => 0.20],
    ]);
    expect($matrix[0]['quadrant'])->toBe('winner')
        ->and($matrix[1]['quadrant'])->toBe('strong_hook_weak_hold');

    $tagged = UtmTagger::tagContent('Check https://example.com/launch', 'linkedin', 'q4 launch');
    expect($tagged)->toContain('utm_source=linkedin')
        ->and($tagged)->toContain('utm_campaign=q4_launch');
    $cohort = app(EvaluateLearningCohort::class)->evaluate([100, 100, 100], [130, 125, 135], 15.0);
    expect($cohort['verdict'])->toBe('validated_win');

    SocialAccount::factory()->instagram()->create([
        'workspace_id' => $workspace->id,
        'platform' => Platform::Instagram,
        'username' => 'goodform_hq',
        'token_expires_at' => now()->addHours(12),
    ]);
    $this->artisan('goodform:oauth-health', ['--hours' => 72, '--json' => true])
        ->assertExitCode(0);

    $csv = "content,platform\n\"First imported post\",linkedin\n\"Second imported post\",x";
    $import = app(ImportBulkCsvPosts::class)->handle($workspace, $user, $csv, 'draft');
    expect($import['imported_count'])->toBe(2)
        ->and($import['enforced_status'])->toBe(PostStatus::Draft->value);

    $diff = app(LearnFromEditDiff::class)->analyze(
        'Let us delve into this game-changer — it is a tapestry of synergy #growth',
        'Here is how the workflow works in practice.',
    );
    expect($diff['proposed_rules'])->not->toBeEmpty();

    $streak = app(CalculatePostingStreak::class)->handle($workspace);
    expect($streak['current_streak_days'])->toBeInt();
});
