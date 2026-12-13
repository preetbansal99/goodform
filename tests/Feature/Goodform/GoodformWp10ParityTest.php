<?php

declare(strict_types=1);

use App\Actions\Goodform\BrandProfile;
use App\Actions\Post\Approval\RequestHumanReview;
use App\Enums\Post\Status as PostStatus;
use App\Jobs\RefreshGoodformPublicTrends;
use App\Mcp\Resources\Goodform\BrandProfileResource;
use App\Mcp\Resources\Goodform\LearningMemoryResource;
use App\Mcp\Resources\Goodform\TrendsLatestResource;
use App\Mcp\Servers\GoodformIntelligenceServer;
use App\Mcp\Tools\Goodform\RequestHumanReviewTool;
use App\Mcp\Tools\Post\ApprovePostTool;
use App\Mcp\Tools\Post\RejectPostTool;
use App\Models\Post;
use App\Models\User;
use App\Models\Workspace;
use App\Support\Idempotency;
use App\Support\PostApproval;
use Illuminate\Support\Facades\Queue;
use Illuminate\Validation\ValidationException;

it('replays identical idempotent operations and rejects mismatched payloads', function () {
    $calls = 0;

    $first = Idempotency::run(
        'ws-1',
        'test:op',
        'key-123',
        ['value' => 'alpha'],
        function () use (&$calls): array {
            $calls++;

            return ['ok' => true, 'count' => $calls];
        },
    );

    $second = Idempotency::run(
        'ws-1',
        'test:op',
        'key-123',
        ['value' => 'alpha'],
        function () use (&$calls): array {
            $calls++;

            return ['ok' => true, 'count' => $calls];
        },
    );

    expect($first['replayed'])->toBeFalse()
        ->and($second['replayed'])->toBeTrue()
        ->and($second['payload'])->toBe($first['payload'])
        ->and($calls)->toBe(1);

    expect(fn () => Idempotency::run(
        'ws-1',
        'test:op',
        'key-123',
        ['value' => 'beta'],
        fn (): array => ['ok' => true],
    ))->toThrow(ValidationException::class);
});

it('registers Goodform resources and RequestHumanReviewTool on GoodformIntelligenceServer without ApprovePostTool', function () {
    $reflection = new ReflectionClass(GoodformIntelligenceServer::class);
    $defaults = $reflection->getDefaultProperties();

    expect($defaults['tools'])
        ->toContain(RequestHumanReviewTool::class)
        ->not->toContain(ApprovePostTool::class)
        ->not->toContain(RejectPostTool::class)
        ->and($defaults['resources'])
        ->toContain(BrandProfileResource::class)
        ->toContain(TrendsLatestResource::class)
        ->toContain(LearningMemoryResource::class);
});

it('updates, reads, and clears brand profile with hash verification', function () {
    $user = User::factory()->create();
    $workspace = Workspace::factory()->create(['user_id' => $user->id]);

    $updated = BrandProfile::update($workspace, "# Brand Voice\nDirect, evidence-backed.");

    expect($updated['markdown'])->toBe("# Brand Voice\nDirect, evidence-backed.")
        ->and($updated['hash'])->toBe(hash('sha256', "# Brand Voice\nDirect, evidence-backed."))
        ->and($updated['bytes'])->toBeGreaterThan(0);

    $cleared = BrandProfile::clear($workspace);
    expect($cleared['markdown'])->toBeNull()
        ->and($cleared['hash'])->toBeNull()
        ->and($cleared['bytes'])->toBe(0);
});

it('hands off a draft post to human review without self-approving', function () {
    Queue::fake();

    $user = User::factory()->create();
    $workspace = Workspace::factory()->create(['user_id' => $user->id]);
    $post = Post::factory()->create([
        'workspace_id' => $workspace->id,
        'user_id' => $user->id,
        'status' => PostStatus::Draft,
        'content' => '<p>Draft awaiting human review</p>',
    ]);

    $handoff = RequestHumanReview::execute($post, $user, $post->review_revision);
    $post->refresh();

    expect($handoff['status'])->toBe('awaiting_human_review')
        ->and($handoff['review_revision'])->toBe($post->review_revision)
        ->and($handoff['content_hash'])->toBe(PostApproval::digest($post))
        ->and($post->status)->toBe(PostStatus::PendingApproval)
        ->and(PostApproval::hasApproval($post))->toBeFalse();
});

it('queues async trend desk refreshes via REST v1 endpoint', function () {
    Queue::fake();

    $token = createApiTestToken();
    $response = $this->withToken($token['plain_token'])
        ->postJson('/api/v1/goodform/trends/refresh');

    $response->assertStatus(202)
        ->assertJsonPath('data.status', 'queued');

    Queue::assertPushed(RefreshGoodformPublicTrends::class);
});
