<?php

declare(strict_types=1);

use App\Actions\Post\ScheduleNextOccurrence;
use App\Enums\Post\ApprovalDecision;
use App\Enums\Post\RecurrenceFrequency;
use App\Enums\Post\Status as PostStatus;
use App\Enums\PostPlatform\ContentType;
use App\Jobs\PublishPost;
use App\Jobs\PublishToSocialPlatform;
use App\Jobs\Repurpose\ProcessRepurposeItem;
use App\Mcp\Servers\TryPostServer;
use App\Mcp\Tools\Post\ApprovePostTool;
use App\Mcp\Tools\Post\AttachMediaFromUploadTool;
use App\Mcp\Tools\Post\PublishPostTool;
use App\Models\Media;
use App\Models\Post;
use App\Models\Repurpose;
use App\Models\RepurposeItem;
use App\Models\SocialAccount;
use App\Models\User;
use App\Models\Workspace;
use App\Services\Post\MediaAttacher;
use App\Services\Repurpose\CaptionAdapter;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;

/** @return array{owner: User, workspace: Workspace, channel: SocialAccount} */
function goodformReviewContext(): array
{
    $owner = User::factory()->create();
    $workspace = Workspace::factory()->for($owner, 'owner')->create(['account_id' => $owner->account_id]);
    $workspace->members()->attach($owner->id, membershipPivot('admin'));
    $owner->update(['current_workspace_id' => $workspace->id]);

    return [
        'owner' => $owner,
        'workspace' => $workspace,
        'channel' => SocialAccount::factory()->for($workspace)->linkedin()->create(['timezone' => 'UTC']),
    ];
}

/** @return array{review_revision: int, checks: array{evidence: true, voice: true, rights: true}} */
function goodformApprovalPayload(int $revision = 1): array
{
    return ['review_revision' => $revision, 'checks' => postApprovalChecks()];
}

function goodformPendingReview(SocialAccount $channel, User $owner): Post
{
    return Post::factory()->forAccount($channel)->pendingApproval()->create([
        'user_id' => $owner->id,
        'content' => 'Reviewed caption',
    ]);
}

test('an owner cannot publish a new post before a human reviews it', function () {
    ['owner' => $owner, 'workspace' => $workspace, 'channel' => $channel] = goodformReviewContext();
    Queue::fake([PublishPost::class]);

    $this->actingAs($owner)->post(route('app.posts.store'), [
        'status' => PostStatus::Publishing->value,
        'content' => 'Owner caption',
        'media' => [],
        'destinations' => [[
            'social_account_id' => $channel->id,
            'content_type' => ContentType::LinkedInPost->value,
            'meta' => [],
        ]],
    ])->assertRedirect()->assertSessionHasNoErrors();

    $this->assertDatabaseHas('posts', [
        'workspace_id' => $workspace->id,
        'social_account_id' => $channel->id,
        'user_id' => $owner->id,
        'status' => PostStatus::PendingApproval->value,
        'review_revision' => 1,
        'approved_revision' => null,
    ]);
    Queue::assertNotPushed(PublishPost::class);
});

test('an owner API token creates a review request when asked to publish immediately', function () {
    ['owner' => $owner, 'workspace' => $workspace, 'channel' => $channel] = goodformReviewContext();
    $token = passportToken($owner, $workspace);
    Queue::fake([PublishPost::class]);

    $response = $this->withToken($token)->postJson(route('api.posts.store'), [
        'status' => PostStatus::Publishing->value,
        'content' => 'API caption',
        'social_account_id' => $channel->id,
        'content_type' => ContentType::LinkedInPost->value,
    ])->assertCreated()->assertJsonPath('status', PostStatus::PendingApproval->value);

    $this->assertDatabaseHas('posts', [
        'id' => $response->json('id'),
        'workspace_id' => $workspace->id,
        'status' => PostStatus::PendingApproval->value,
        'approved_revision' => null,
    ]);
    Queue::assertNotPushed(PublishPost::class);
});

test('an owner MCP publishing request still requires human review', function () {
    ['owner' => $owner, 'channel' => $channel] = goodformReviewContext();
    $post = Post::factory()->forAccount($channel)->create(['user_id' => $owner->id, 'content' => 'MCP caption']);
    Queue::fake([PublishPost::class]);

    TryPostServer::actingAs($owner)
        ->tool(PublishPostTool::class, ['post_id' => $post->id])
        ->assertOk();

    $this->assertDatabaseHas('posts', [
        'id' => $post->id,
        'status' => PostStatus::PendingApproval->value,
        'approved_revision' => null,
    ]);
    Queue::assertNotPushed(PublishPost::class);
});

test('approving a revision records the reviewer and leaves the post off the schedule', function () {
    ['owner' => $owner, 'channel' => $channel] = goodformReviewContext();
    $post = goodformPendingReview($channel, $owner);
    Queue::fake([PublishPost::class]);

    $this->actingAs($owner)->put(route('app.posts.approve', $post), goodformApprovalPayload())
        ->assertRedirect()->assertSessionHasNoErrors();

    $this->assertDatabaseHas('posts', [
        'id' => $post->id,
        'status' => PostStatus::Draft->value,
        'schedule_mode' => null,
        'approved_revision' => 1,
        'approved_by' => $owner->id,
    ]);
    expect($post->fresh()->approved_content_hash)->toBeString()->toHaveLength(64);
    $this->assertDatabaseHas('post_reviews', [
        'post_id' => $post->id,
        'reviewer_id' => $owner->id,
        'revision' => 1,
        'decision' => ApprovalDecision::Approved->value,
    ]);
    Queue::assertNotPushed(PublishPost::class);
});

test('publishing the approved revision requires a separate explicit action', function () {
    ['owner' => $owner, 'channel' => $channel] = goodformReviewContext();
    $post = goodformPendingReview($channel, $owner);
    Queue::fake([PublishPost::class]);
    $this->actingAs($owner)->put(route('app.posts.approve', $post), goodformApprovalPayload())->assertSessionHasNoErrors();

    $this->put(route('app.posts.schedule.update', $post), ['action' => 'publish_now'])
        ->assertRedirect()->assertSessionHasNoErrors();

    $this->assertDatabaseHas('posts', [
        'id' => $post->id,
        'status' => PostStatus::Publishing->value,
        'review_revision' => 1,
        'approved_revision' => 1,
    ]);
    Queue::assertPushed(PublishPost::class, fn (PublishPost $job): bool => $job->post->is($post));
});

test('editing an approved caption while requesting publication invalidates its approval', function () {
    ['owner' => $owner, 'channel' => $channel] = goodformReviewContext();
    $post = goodformPendingReview($channel, $owner);
    Queue::fake([PublishPost::class]);
    $this->actingAs($owner)->put(route('app.posts.approve', $post), goodformApprovalPayload())->assertSessionHasNoErrors();

    $this->put(route('app.posts.update', $post), [
        'status' => PostStatus::Publishing->value,
        'content' => 'Edited caption',
        'content_type' => ContentType::LinkedInPost->value,
    ])->assertRedirect()->assertSessionHasNoErrors();

    $this->assertDatabaseHas('posts', [
        'id' => $post->id,
        'status' => PostStatus::PendingApproval->value,
        'review_revision' => 2,
        'approved_revision' => null,
        'approved_content_hash' => null,
    ]);
    expect($post->fresh()->content)->toContain('Edited caption');
    Queue::assertNotPushed(PublishPost::class);
});

test('attaching media through MCP returns an approved scheduled post for review', function () {
    ['owner' => $owner, 'workspace' => $workspace, 'channel' => $channel] = goodformReviewContext();
    $post = goodformPendingReview($channel, $owner);
    Queue::fake([PublishPost::class]);
    Storage::fake();
    $token = (string) Str::uuid();
    Media::factory()->stored()->create([
        'mediable_type' => $workspace->getMorphClass(),
        'mediable_id' => $workspace->id,
        'collection' => 'uploads',
        'upload_token' => $token,
    ]);
    $this->actingAs($owner)->put(route('app.posts.approve', $post), goodformApprovalPayload())->assertSessionHasNoErrors();
    $this->put(route('app.posts.update', $post), [
        'status' => PostStatus::Scheduled->value,
        'scheduled_at' => now()->addDay()->toIso8601String(),
    ])->assertSessionHasNoErrors();
    expect($post->fresh()->status)->toBe(PostStatus::Scheduled);

    TryPostServer::actingAs($owner)
        ->tool(AttachMediaFromUploadTool::class, ['post_id' => $post->id, 'upload_token' => $token])
        ->assertOk();

    $this->assertDatabaseHas('posts', [
        'id' => $post->id,
        'status' => PostStatus::PendingApproval->value,
        'approved_revision' => null,
        'approved_content_hash' => null,
    ]);
    expect($post->fresh()->media)->toHaveCount(1);
    Queue::assertNotPushed(PublishPost::class);
});

test('a review submitted from an earlier revision cannot approve an edited post', function () {
    ['owner' => $owner, 'channel' => $channel] = goodformReviewContext();
    $post = goodformPendingReview($channel, $owner);
    Queue::fake([PublishPost::class]);
    $this->actingAs($owner)->put(route('app.posts.update', $post), [
        'status' => PostStatus::Scheduled->value,
        'scheduled_at' => now()->addDay()->toIso8601String(),
        'content' => 'Edited during review',
        'content_type' => ContentType::LinkedInPost->value,
    ])->assertSessionHasNoErrors();

    $this->putJson(route('app.posts.approve', $post), goodformApprovalPayload())
        ->assertUnprocessable()->assertJsonValidationErrors('review_revision');

    $this->assertDatabaseHas('posts', [
        'id' => $post->id,
        'status' => PostStatus::PendingApproval->value,
        'review_revision' => 2,
        'approved_revision' => null,
    ]);
    $this->assertDatabaseMissing('post_reviews', ['post_id' => $post->id]);
    Queue::assertNotPushed(PublishPost::class);
});

test('approval requires an explicit true for each review check', function (array $checks, string $field) {
    ['owner' => $owner, 'channel' => $channel] = goodformReviewContext();
    $post = goodformPendingReview($channel, $owner);

    $this->actingAs($owner)->putJson(route('app.posts.approve', $post), [
        'review_revision' => 1,
        'checks' => $checks,
    ])->assertUnprocessable()->assertJsonValidationErrors($field);

    $this->assertDatabaseHas('posts', ['id' => $post->id, 'approved_revision' => null]);
})->with([
    'omitted evidence' => [['voice' => true, 'rights' => true], 'checks.evidence'],
    'unchecked voice' => [['evidence' => true, 'voice' => false, 'rights' => true], 'checks.voice'],
    'truthy rights' => [['evidence' => true, 'voice' => true, 'rights' => 1], 'checks.rights'],
]);

test('an owner in another workspace receives a 404 when attempting to approve', function () {
    ['owner' => $owner] = goodformReviewContext();
    $foreign = Post::factory()->pendingApproval()->create();

    $this->actingAs($owner)->putJson(route('app.posts.approve', $foreign), goodformApprovalPayload())
        ->assertNotFound();

    $this->assertDatabaseHas('posts', ['id' => $foreign->id, 'approved_revision' => null]);
});

test('an API approval request with an owner token returns 403', function () {
    ['owner' => $owner, 'workspace' => $workspace, 'channel' => $channel] = goodformReviewContext();
    $token = passportToken($owner, $workspace);
    $post = goodformPendingReview($channel, $owner);

    $this->withToken($token)->postJson(route('api.posts.approve', $post), goodformApprovalPayload())
        ->assertForbidden();

    $this->assertDatabaseHas('posts', ['id' => $post->id, 'approved_revision' => null]);
});

test('the MCP approval tool cannot record a human review even for the owner', function () {
    ['owner' => $owner, 'channel' => $channel] = goodformReviewContext();
    $post = goodformPendingReview($channel, $owner);

    TryPostServer::actingAs($owner)
        ->tool(ApprovePostTool::class, ['post_id' => $post->id, ...goodformApprovalPayload()])
        ->assertHasErrors();

    $this->assertDatabaseHas('posts', ['id' => $post->id, 'approved_revision' => null]);
});

test('the scheduler never dispatches a due post that has no approval proof', function () {
    $this->freezeTime();
    ['owner' => $owner, 'channel' => $channel] = goodformReviewContext();
    $post = Post::factory()->forAccount($channel)->scheduled()->create([
        'user_id' => $owner->id,
        'scheduled_at' => now()->subMinute(),
        'content' => 'Old scheduled caption',
    ]);
    Queue::fake([PublishPost::class]);

    $this->artisan('posts:process-scheduled')->assertSuccessful();

    $this->assertDatabaseHas('posts', ['id' => $post->id, 'status' => PostStatus::PendingApproval->value]);
    Queue::assertNotPushed(PublishPost::class);
});

test('a publication worker will not send content that differs from its approved revision', function () {
    ['owner' => $owner, 'channel' => $channel] = goodformReviewContext();
    $post = goodformPendingReview($channel, $owner);
    $this->actingAs($owner)->put(route('app.posts.approve', $post), goodformApprovalPayload())->assertSessionHasNoErrors();
    Post::query()->whereKey($post->id)->update([
        'content' => 'Content changed outside the composer',
        'status' => PostStatus::Publishing,
    ]);
    $endpoint = config('trypost.platforms.linkedin.api').'/rest/posts';
    Http::fake([$endpoint => Http::response(null, 201, ['x-restli-id' => 'urn:li:share:unapproved'])]);

    (new PublishToSocialPlatform($post->fresh()))->handle();

    Http::assertNotSent(fn (Request $request): bool => $request->url() === $endpoint);
    $this->assertDatabaseHas('posts', ['id' => $post->id, 'platform_post_id' => null]);
});

test('a new recurrence occurrence requires approval independently of the previous one', function () {
    $this->freezeTime();
    ['owner' => $owner, 'channel' => $channel] = goodformReviewContext();
    $post = goodformPendingReview($channel, $owner);
    $this->actingAs($owner)->put(route('app.posts.approve', $post), goodformApprovalPayload())->assertSessionHasNoErrors();
    $post->refresh()->update([
        'status' => PostStatus::Published,
        'scheduled_at' => now()->subDay(),
        'recurrence_interval' => 1,
        'recurrence_frequency' => RecurrenceFrequency::Week,
        'recurrence_remaining' => 2,
    ]);
    Queue::fake([PublishPost::class]);

    $occurrence = ScheduleNextOccurrence::execute($post)->sole();

    $this->assertDatabaseHas('posts', [
        'id' => $occurrence->id,
        'social_account_id' => $channel->id,
        'status' => PostStatus::PendingApproval->value,
        'review_revision' => 1,
        'approved_revision' => null,
        'approved_content_hash' => null,
    ]);
    Queue::assertNotPushed(PublishPost::class);
});

test('repurposing in publish mode waits for review even when the owner configured it', function () {
    ['owner' => $owner, 'workspace' => $workspace] = goodformReviewContext();
    $source = SocialAccount::factory()->for($workspace)->instagram()->create();
    $destination = SocialAccount::factory()->for($workspace)->youtube()->create();
    $repurpose = Repurpose::factory()->active()->create([
        'workspace_id' => $workspace->id,
        'user_id' => $owner->id,
        'source_social_account_id' => $source->id,
        'destinations' => [[
            'social_account_id' => $destination->id,
            'content_type' => ContentType::YouTubeShort->value,
            'meta' => [],
        ]],
    ]);
    $item = RepurposeItem::factory()->for($repurpose)->create();
    $url = 'https://93.184.216.34/v.mp4';
    Storage::fake();
    Http::fake([$url => Http::response(file_get_contents(base_path('tests/fixtures/sample.mp4')), 200, ['Content-Type' => 'video/mp4'])]);
    Queue::fake([PublishPost::class]);

    (new ProcessRepurposeItem($item, $url, 'Repurposed caption'))->handle(app(MediaAttacher::class), app(CaptionAdapter::class));

    $this->assertDatabaseHas('posts', [
        'repurpose_item_id' => $item->id,
        'social_account_id' => $destination->id,
        'status' => PostStatus::PendingApproval->value,
        'approved_revision' => null,
    ]);
    Queue::assertNotPushed(PublishPost::class);
});
