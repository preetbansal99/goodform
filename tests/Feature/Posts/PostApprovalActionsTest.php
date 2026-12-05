<?php

declare(strict_types=1);

use App\Actions\Post\Approval\ApprovePost;
use App\Actions\Post\CreatePosts;
use App\Actions\Post\Queue\BuildQueueTimeline;
use App\Actions\Post\UpdatePost;
use App\Enums\Post\ScheduleMode;
use App\Enums\Post\Status as PostStatus;
use App\Enums\PostPlatform\ContentType;
use App\Enums\SocialAccount\Platform;
use App\Enums\Webhook\EventType;
use App\Jobs\DispatchWebhook;
use App\Jobs\PublishPost;
use App\Models\Post;
use App\Models\SocialAccount;
use App\Models\User;
use App\Models\Webhook;
use App\Models\Workspace;
use App\Support\PostApproval;
use App\Support\PostingSchedule;
use Carbon\CarbonImmutable;
use Illuminate\Contracts\Cache\Lock;
use Illuminate\Contracts\Cache\LockTimeoutException;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Queue;

beforeEach(function () {
    Queue::fake();
    $this->travelTo(CarbonImmutable::parse('2026-10-05 08:00', 'America/Sao_Paulo'));

    $this->owner = User::factory()->create();
    $this->workspace = Workspace::factory()->create(['account_id' => $this->owner->account_id, 'user_id' => $this->owner->id]);
    $this->workspace->members()->attach($this->owner->id, membershipPivot('admin'));
    $this->owner->update(['current_workspace_id' => $this->workspace->id]);
    $this->requester = workspaceMember($this->workspace, 'approval');

    $this->channel = SocialAccount::factory()->create([
        'workspace_id' => $this->workspace->id,
        'platform' => Platform::LinkedIn,
        'timezone' => 'America/Sao_Paulo',
        'posting_schedule' => PostingSchedule::empty()->withTime(1, '09:00')->withTime(3, '09:00')->withTime(5, '09:00'),
    ]);
});

/**
 * @param  array<string, mixed>  $overrides
 */
function approvalActionsPost(object $test, User $author, array $overrides = []): Post
{
    return CreatePosts::execute($test->workspace, $author, [
        'status' => 'scheduled',
        'queue' => 'next',
        'content' => 'Please approve',
        'media' => [],
        'destinations' => [[
            'social_account_id' => $test->channel->id,
            'content_type' => ContentType::LinkedInPost->value,
            'meta' => [],
        ]],
        ...$overrides,
    ])->sole();
}

function approvalActionsSlot(Post $post): ?string
{
    return $post->refresh()->scheduled_at?->setTimezone('America/Sao_Paulo')->format('D H:i');
}

/** @param array<string, mixed> $timing */
function approvalActionsScheduled(object $test, array $timing = []): Post
{
    $post = approvalActionsPost($test, $test->owner, $timing);
    ApprovePost::execute($post, $test->owner, $post->review_revision, postApprovalChecks());

    return UpdatePost::execute($test->workspace, $post, ['status' => 'scheduled', 'queue' => 'next', ...$timing], $test->owner)['post'];
}

test('an approved queue request goes to the top only when explicitly placed there', function () {
    $queued = approvalActionsScheduled($this);
    $request = approvalActionsPost($this, $this->requester, ['queue' => 'top']);

    $this->actingAs($this->owner)
        ->put(route('app.posts.approve', $request), postApprovalPayload($request))
        ->assertSessionHasNoErrors();

    expect($request->refresh()->status)->toBe(PostStatus::Draft)
        ->and(approvalActionsSlot($queued))->toBe('Mon 09:00');

    $this->put(route('app.posts.schedule.update', $request), ['action' => 'queue_top'])->assertSessionHasNoErrors();

    $request->refresh();

    expect($request->status)->toBe(PostStatus::Scheduled)
        ->and($request->schedule_mode)->toBe(ScheduleMode::Queue)
        ->and(approvalActionsSlot($request))->toBe('Mon 09:00')
        ->and(approvalActionsSlot($queued))->toBe('Wed 09:00')
        ->and($request->approved_by)->toBe($this->owner->id)
        ->and($request->approved_at)->not->toBeNull()
        ->and($request->approval_queue_position)->toBeNull();
});

test('an approved custom request can be explicitly scheduled at its requested time', function () {
    $at = CarbonImmutable::parse('2026-10-08 18:30', 'America/Sao_Paulo');
    $request = approvalActionsPost($this, $this->requester, ['queue' => null, 'scheduled_at' => $at->toIso8601String()]);

    $this->actingAs($this->owner)
        ->put(route('app.posts.approve', $request), postApprovalPayload($request))
        ->assertSessionHasNoErrors();
    expect($request->refresh()->status)->toBe(PostStatus::Draft);

    $this->put(route('app.posts.update', $request), ['status' => 'scheduled', 'scheduled_at' => $at->toIso8601String()])
        ->assertSessionHasNoErrors();

    $request->refresh();

    expect($request->status)->toBe(PostStatus::Scheduled)
        ->and($request->schedule_mode)->toBe(ScheduleMode::Custom)
        ->and($request->scheduled_at->equalTo($at))->toBeTrue();
});

test('scheduling an approved post after its requested time asks for a new time', function () {
    $request = approvalActionsPost($this, $this->requester, ['queue' => null, 'scheduled_at' => now()->addHour()->toIso8601String()]);
    $this->travel(2)->hours();

    $this->actingAs($this->owner)
        ->put(route('app.posts.approve', $request), postApprovalPayload($request))
        ->assertSessionHasNoErrors();

    $this->put(route('app.posts.update', $request), ['status' => 'scheduled'])
        ->assertSessionHasErrors('scheduled_at');

    expect($request->fresh()->status)->toBe(PostStatus::Draft)
        ->and($request->fresh()->approved_by)->toBe($this->owner->id);

    $newTime = now()->addDay();

    $this->put(route('app.posts.update', $request), ['status' => 'scheduled', 'scheduled_at' => $newTime->toIso8601String()])
        ->assertSessionHasNoErrors();

    expect($request->fresh()->status)->toBe(PostStatus::Scheduled)
        ->and($request->fresh()->scheduled_at->equalTo($newTime))->toBeTrue();
});

test('an approved request can still be explicitly published after its requested time', function () {
    $request = approvalActionsPost($this, $this->requester, ['queue' => null, 'scheduled_at' => now()->addHour()->toIso8601String()]);
    $this->travel(2)->hours();

    $this->actingAs($this->owner)
        ->put(route('app.posts.approve', $request), postApprovalPayload($request))
        ->assertSessionHasNoErrors();

    $this->put(route('app.posts.schedule.update', $request), ['action' => 'publish_now'])
        ->assertSessionHasNoErrors();

    expect($request->fresh()->status)->toBe(PostStatus::Publishing)
        ->and($request->fresh()->approved_by)->toBe($this->owner->id)
        ->and($request->fresh()->scheduled_at->equalTo(now()))->toBeTrue();
    Queue::assertPushed(PublishPost::class);
});

test('an approved request without a time needs one for scheduling and can still publish now', function () {
    $request = approvalActionsPost($this, $this->requester, ['status' => 'publishing', 'queue' => null]);

    $this->actingAs($this->owner)
        ->put(route('app.posts.approve', $request), postApprovalPayload($request))
        ->assertSessionHasNoErrors();

    $this->put(route('app.posts.update', $request), ['status' => 'scheduled'])
        ->assertSessionHasErrors('scheduled_at');

    $this->put(route('app.posts.schedule.update', $request), ['action' => 'publish_now'])
        ->assertSessionHasNoErrors();

    expect($request->fresh()->status)->toBe(PostStatus::Publishing)
        ->and($request->fresh()->approved_by)->toBe($this->owner->id);
    Queue::assertPushed(PublishPost::class);
});

test('a channel without posting times cannot queue an approved request', function () {
    $request = approvalActionsPost($this, $this->requester);
    $this->channel->update(['posting_schedule' => null]);

    $this->actingAs($this->owner)
        ->put(route('app.posts.approve', $request), postApprovalPayload($request))
        ->assertSessionHasNoErrors();

    $this->put(route('app.posts.schedule.update', $request), ['action' => 'queue_next'])
        ->assertSessionHasErrors('queue');

    expect($request->fresh()->status)->toBe(PostStatus::Draft)
        ->and($request->fresh()->approved_by)->toBe($this->owner->id);
});

test('a second approval is rejected', function () {
    $request = approvalActionsPost($this, $this->requester);

    $this->actingAs($this->owner)->put(route('app.posts.approve', $request), postApprovalPayload($request))->assertSessionHasNoErrors();
    $this->actingAs($this->owner)->put(route('app.posts.approve', $request), postApprovalPayload($request))->assertSessionHasErrors('post');

    $this->assertDatabaseCount('post_reviews', 1);
    expect($request->fresh()->status)->toBe(PostStatus::Draft);
});

test('rejecting moves the post back to drafts and keeps its time', function () {
    $at = CarbonImmutable::parse('2026-10-08 18:30', 'America/Sao_Paulo');
    $request = approvalActionsPost($this, $this->requester, ['queue' => null, 'scheduled_at' => $at->toIso8601String()]);

    $this->actingAs($this->owner)
        ->put(route('app.posts.reject', $request), ['review_revision' => $request->review_revision, 'reason' => 'Revise the introduction.'])
        ->assertSessionHasNoErrors();

    $request->refresh();

    expect($request->status)->toBe(PostStatus::Draft)
        ->and($request->schedule_mode)->toBeNull()
        ->and($request->approval_requested_at)->toBeNull()
        ->and($request->scheduled_at->equalTo($at))->toBeTrue();
});

test('a direct publisher who is not an admin can approve', function () {
    $request = approvalActionsPost($this, $this->requester);

    $this->actingAs(workspaceMember($this->workspace, 'member'))
        ->put(route('app.posts.approve', $request), postApprovalPayload($request))
        ->assertSessionHasNoErrors();

    expect($request->fresh()->status)->toBe(PostStatus::Draft)
        ->and($request->fresh()->approved_revision)->toBe($request->review_revision);
});

test('members who need approval cannot approve or reject', function () {
    $request = approvalActionsPost($this, $this->requester);

    $this->actingAs(workspaceMember($this->workspace, 'approval'))
        ->put(route('app.posts.approve', $request), postApprovalPayload($request))
        ->assertForbidden();

    $this->actingAs($this->requester)
        ->put(route('app.posts.reject', $request), ['review_revision' => $request->review_revision, 'reason' => 'Revise the introduction.'])
        ->assertForbidden();

    expect($request->fresh()->status)->toBe(PostStatus::PendingApproval);
});

test('a post of another workspace is not found', function () {
    $foreign = Post::factory()->pendingApproval()->create();

    $this->actingAs($this->owner)->put(route('app.posts.approve', $foreign), postApprovalPayload($foreign))->assertNotFound();
    $this->actingAs($this->owner)->put(route('app.posts.reject', $foreign), ['review_revision' => $foreign->review_revision, 'reason' => 'Revise the introduction.'])->assertNotFound();
});

test('the post scheduled webhook waits for scheduling after approval', function () {
    Webhook::factory()->create([
        'workspace_id' => $this->workspace->id,
        'events' => [EventType::PostScheduled->value],
    ]);
    $request = approvalActionsPost($this, $this->requester);

    $this->actingAs($this->owner)
        ->put(route('app.posts.approve', $request), postApprovalPayload($request))
        ->assertSessionHasNoErrors();

    Queue::assertNotPushed(DispatchWebhook::class, fn (DispatchWebhook $job): bool => $job->eventType === EventType::PostScheduled->value);

    $this->put(route('app.posts.schedule.update', $request), ['action' => 'queue_next'])->assertSessionHasNoErrors();

    Queue::assertPushed(DispatchWebhook::class, fn (DispatchWebhook $job): bool => $job->eventType === EventType::PostScheduled->value
        && data_get($job->payload, 'id') === $request->id);
});

test('approving while another approval holds the post reports the queue as busy', function () {
    $request = approvalActionsPost($this, $this->requester);
    $lock = Mockery::mock(Lock::class);
    $lock->shouldReceive('block')->andThrow(new LockTimeoutException);
    Cache::partialMock()->shouldReceive('lock')->with("post-approval:{$request->id}", PostApproval::LOCK_SECONDS)->andReturn($lock);

    $this->actingAs($this->owner)
        ->put(route('app.posts.approve', $request), postApprovalPayload($request))
        ->assertSessionHasErrors(['queue' => __('posts.errors.queue_busy')]);

    expect($request->fresh()->status)->toBe(PostStatus::PendingApproval);
});

test('approving a request that misses required meta keeps it pending', function () {
    $request = Post::factory()
        ->forAccount(SocialAccount::factory()->discord()->create(['workspace_id' => $this->workspace->id]), ContentType::DiscordMessage)
        ->pendingApproval()
        ->create(['user_id' => $this->requester->id]);

    $this->actingAs($this->owner)
        ->put(route('app.posts.approve', $request), postApprovalPayload($request))
        ->assertSessionHasErrors();

    expect(session('errors')->all())->toContain(__('posts.form.discord.channel_required'))
        ->and($request->fresh()->status)->toBe(PostStatus::PendingApproval)
        ->and($request->fresh()->approved_by)->toBeNull();
});

test('rejecting while another approval holds the post reports the queue as busy', function () {
    $request = approvalActionsPost($this, $this->requester);
    $lock = Mockery::mock(Lock::class);
    $lock->shouldReceive('block')->andThrow(new LockTimeoutException);
    Cache::partialMock()->shouldReceive('lock')->with("post-approval:{$request->id}", PostApproval::LOCK_SECONDS)->andReturn($lock);

    $this->actingAs($this->owner)
        ->put(route('app.posts.reject', $request), ['review_revision' => $request->review_revision, 'reason' => 'Revise the introduction.'])
        ->assertSessionHasErrors(['queue' => __('posts.errors.queue_busy')]);

    expect($request->fresh()->status)->toBe(PostStatus::PendingApproval);
});

test('saving a pending post from the composer waits for the same review lock', function () {
    $request = approvalActionsPost($this, $this->requester);
    $lock = Mockery::mock(Lock::class);
    $lock->shouldReceive('block')->andThrow(new LockTimeoutException);
    Cache::partialMock()->shouldReceive('lock')->with("post-approval:{$request->id}", PostApproval::LOCK_SECONDS)->andReturn($lock);

    $this->actingAs($this->owner)
        ->put(route('app.posts.update', $request), ['status' => 'scheduled', 'content_type' => ContentType::LinkedInPost->value, 'queue' => 'next', 'content' => 'Edited in the composer'])
        ->assertSessionHasErrors(['queue' => __('posts.errors.queue_busy')]);

    expect($request->fresh()->status)->toBe(PostStatus::PendingApproval);
});

function approvalActionsEditQueued(object $test, Post $post): void
{
    $test->actingAs($test->requester)
        ->put(route('app.posts.update', $post), ['status' => 'scheduled', 'content_type' => ContentType::LinkedInPost->value, 'queue' => 'next', 'content' => 'Edited by the member'])
        ->assertSessionHasNoErrors();
}

test('an edited queued post reserves its slot during review and can be queued explicitly after approval', function () {
    $edited = approvalActionsScheduled($this);
    approvalActionsEditQueued($this, $edited);
    $edited->refresh();

    expect($edited->status)->toBe(PostStatus::PendingApproval)
        ->and($edited->schedule_mode)->toBe(ScheduleMode::Queue)
        ->and(approvalActionsSlot($edited))->toBe('Mon 09:00');

    $other = approvalActionsScheduled($this);
    $top = approvalActionsScheduled($this, ['queue' => 'top']);
    $freeSlots = collect(BuildQueueTimeline::handle($this->workspace, collect([$this->channel->fresh()]), 'America/Sao_Paulo', now()->addDays(7)))
        ->flatMap(fn (array $day): array => $day['items'])
        ->where('type', 'slot')
        ->map(fn (array $item): string => CarbonImmutable::parse($item['at'])->setTimezone('America/Sao_Paulo')->format('D H:i'));

    expect(approvalActionsSlot($other))->toBe('Fri 09:00')
        ->and(approvalActionsSlot($top))->toBe('Wed 09:00')
        ->and($freeSlots->all())->not->toContain('Mon 09:00');

    $this->actingAs($this->owner)
        ->put(route('app.posts.approve', $edited), postApprovalPayload($edited))
        ->assertSessionHasNoErrors();
    expect($edited->refresh()->status)->toBe(PostStatus::Draft);

    $this->put(route('app.posts.schedule.update', $edited), ['action' => 'queue_next'])->assertSessionHasNoErrors();

    expect($edited->refresh()->status)->toBe(PostStatus::Scheduled)
        ->and($edited->schedule_mode)->toBe(ScheduleMode::Queue)
        ->and(approvalActionsSlot($edited))->toBe('Mon 09:00')
        ->and(approvalActionsSlot($other))->toBe('Fri 09:00')
        ->and(approvalActionsSlot($top))->toBe('Wed 09:00');
});

test('rejecting a pending edit of a queued post frees its slot', function () {
    $edited = approvalActionsScheduled($this);
    approvalActionsEditQueued($this, $edited);
    $edited->refresh();

    $this->actingAs($this->owner)
        ->put(route('app.posts.reject', $edited), ['review_revision' => $edited->review_revision, 'reason' => 'Revise the introduction.'])
        ->assertSessionHasNoErrors();

    expect(approvalActionsSlot(approvalActionsScheduled($this)))->toBe('Mon 09:00');
});

test('explicitly queueing an approved edit whose slot vanished takes the first free slot', function () {
    $edited = approvalActionsScheduled($this);
    approvalActionsEditQueued($this, $edited);
    $edited->refresh();

    $this->actingAs($this->owner)
        ->putJson(route('app.channels.posting-schedule.update', $this->channel), [
            'timezone' => 'America/Sao_Paulo',
            'posting_goal' => 2,
            'posting_schedule' => PostingSchedule::empty()->withTime(3, '09:00')->withTime(5, '09:00')->toArray(),
        ])
        ->assertOk();

    $this->actingAs($this->owner)
        ->put(route('app.posts.approve', $edited), postApprovalPayload($edited))
        ->assertSessionHasNoErrors();

    $this->put(route('app.posts.schedule.update', $edited), ['action' => 'queue_next'])->assertSessionHasNoErrors();

    expect(approvalActionsSlot($edited))->toBe('Wed 09:00')
        ->and($edited->schedule_mode)->toBe(ScheduleMode::Queue);
});

test('scheduling an approved poll preserves the reviewed choices', function (string $platform, ContentType $type, array $poll, array $timing) {
    $account = SocialAccount::factory()->{$platform}()->create([
        'workspace_id' => $this->workspace->id,
        'timezone' => 'America/Sao_Paulo',
        'posting_schedule' => PostingSchedule::empty()->withTime(1, '09:00'),
    ]);
    $request = CreatePosts::execute($this->workspace, $this->requester, [
        'status' => 'scheduled',
        'content' => 'Tabs or spaces?',
        'media' => [],
        'destinations' => [[
            'social_account_id' => $account->id,
            'content_type' => $type->value,
            'meta' => ['poll' => $poll],
        ]],
        ...$timing,
    ])->sole();

    expect($request->status)->toBe(PostStatus::PendingApproval)
        ->and($request->content_type)->toBe($type)
        ->and($request->meta['poll'])->toEqual($poll);

    $this->actingAs($this->owner)
        ->put(route('app.posts.approve', $request), postApprovalPayload($request))
        ->assertSessionHasNoErrors();

    $this->put(route('app.posts.update', $request), ['status' => 'scheduled', ...$timing])->assertSessionHasNoErrors();

    expect($request->refresh())
        ->status->toBe(PostStatus::Scheduled)
        ->scheduled_at->not->toBeNull()
        ->content_type->toBe($type)
        ->meta->toEqual(['poll' => $poll]);
})->with([
    'x' => ['x', ContentType::XPoll, ['options' => ['Tabs', 'Spaces'], 'duration_minutes' => 60]],
    'mastodon' => ['mastodon', ContentType::MastodonPoll, ['options' => ['Tabs', 'Spaces'], 'duration_minutes' => 60, 'multiple' => true, 'hide_totals' => true]],
    'threads' => ['threads', ContentType::ThreadsPoll, ['options' => ['Tabs', 'Spaces', 'Both']]],
])->with([
    'custom time' => [fn () => ['queue' => null, 'scheduled_at' => now()->addDays(2)->toIso8601String()]],
    'queue' => [['queue' => 'next']],
]);

test('a channel that lost the publish scope cannot schedule an approved request', function () {
    $request = approvalActionsPost($this, $this->requester, ['queue' => 'top']);
    $this->channel->update(['scopes' => ['openid', 'profile']]);

    $this->actingAs($this->owner)
        ->put(route('app.posts.approve', $request), postApprovalPayload($request))
        ->assertSessionHasNoErrors();

    $this->put(route('app.posts.schedule.update', $request), ['action' => 'queue_top'])
        ->assertSessionHasErrors(['social_account_id' => __('channels.permissions.publish.message', ['network' => Platform::LinkedIn->label()])]);

    expect($request->refresh()->status)->toBe(PostStatus::Draft);
});

test('an approver who cannot manage channels is told an admin needs to reconnect the channel', function () {
    $approver = workspaceMember($this->workspace, 'member');
    $request = approvalActionsPost($this, $this->requester, ['queue' => 'top']);
    $this->channel->update(['scopes' => ['openid', 'profile']]);

    $this->actingAs($approver)
        ->put(route('app.posts.approve', $request), postApprovalPayload($request))
        ->assertSessionHasNoErrors();

    $this->put(route('app.posts.schedule.update', $request), ['action' => 'queue_top'])
        ->assertSessionHasErrors(['social_account_id' => __('channels.permissions.publish.member_message', ['network' => Platform::LinkedIn->label()])]);

    expect($request->refresh()->status)->toBe(PostStatus::Draft);
});
