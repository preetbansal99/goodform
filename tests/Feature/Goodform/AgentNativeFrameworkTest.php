<?php

declare(strict_types=1);

use App\AgentNative\A2a\AgentCardBuilder;
use App\AgentNative\ActionPrivacy;
use App\AgentNative\ActionRegistry;
use App\AgentNative\AgentTeamDelegator;
use App\AgentNative\PrivacyRedactor;
use App\AgentNative\SkillRegistry;
use App\Models\AgentRun;
use App\Models\User;
use App\Models\Workspace;
use Illuminate\Validation\ValidationException;

test('action registry exposes all six shared actions and never registers self-approval', function (): void {
    $registry = app(ActionRegistry::class);
    $names = array_keys($registry->all());

    expect($names)->toContain(
        'get-brand-profile',
        'update-brand-profile',
        'search-trends',
        'get-learning-journal',
        'get-audience-insights',
        'request-human-review',
    );

    expect($names)->not->toContain('approve-post', 'self-approve', 'force-approve');
});

test('privacy redactor enforces persistInChatHistory and opaque HMAC approval IDs', function (): void {
    $privacy = new ActionPrivacy(persistInChatHistory: false, persistInBrowser: true, requiresHumanReview: false);
    $redacted = PrivacyRedactor::forDurableHistory(['email' => 'secret@example.com'], $privacy, 'get-audience-insights');

    expect($redacted)->toBe([
        'redacted' => true,
        'action' => 'get-audience-insights',
        'reason' => 'persist_in_chat_history_disabled',
    ]);

    $approvalId = PrivacyRedactor::issueOpaqueApprovalId('ws-1', 'request-human-review', [
        'post_id' => 'post-1',
        'review_revision' => 2,
    ]);

    expect(PrivacyRedactor::verifyOpaqueApprovalId($approvalId, 'ws-1', 'request-human-review', [
        'review_revision' => 2,
        'post_id' => 'post-1',
    ]))->toBeTrue();

    expect(PrivacyRedactor::verifyOpaqueApprovalId($approvalId, 'ws-1', 'request-human-review', [
        'review_revision' => 3,
        'post_id' => 'post-1',
    ]))->toBeFalse();
});

test('a2a agent card dynamically mirrors registered shared actions', function (): void {
    $card = app(AgentCardBuilder::class)->build();

    expect($card['name'])->toBe('Goodform')
        ->and($card['url'])->toEndWith('/api/v1/a2a')
        ->and($card['skills'])->toHaveCount(count(app(ActionRegistry::class)->all()));
});

test('skill registry loads workspace markdown skills and matches goals', function (): void {
    $skills = app(SkillRegistry::class);

    expect($skills->find('goodform-creator-strategy'))->not->toBeNull()
        ->and($skills->find('goodform-review-handoff'))->not->toBeNull();

    $reviewMatches = $skills->matchForGoal('prepare post for approval handoff');
    expect(array_column($reviewMatches, 'name'))->toContain('goodform-review-handoff');
});

test('agent team delegator enforces CausalEnvelope MAX_HOP_DEPTH', function (): void {
    $delegator = app(AgentTeamDelegator::class);
    $workspace = Workspace::factory()->create();
    $user = User::factory()->create();

    $parentRun = new AgentRun([
        'workspace_id' => $workspace->id,
        'user_id' => $user->id,
        'hop_depth' => 2,
    ]);

    expect(fn () => $delegator->delegate(
        $workspace,
        $user,
        'trend_researcher',
        'Investigate nested trend',
        [],
        $parentRun,
    ))->toThrow(ValidationException::class);
});

test('agent-native fast guard command passes cleanly', function (): void {
    $this->artisan('agent-native:guard')->assertSuccessful();
});
