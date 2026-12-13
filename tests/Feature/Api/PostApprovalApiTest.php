<?php

declare(strict_types=1);

use App\Actions\Post\CreatePosts;
use App\Enums\Post\Status as PostStatus;
use App\Enums\PostPlatform\ContentType;
use App\Models\Post;
use App\Models\SocialAccount;
use App\Models\User;
use App\Models\Workspace;
use App\Support\PostApproval;
use App\Support\PostingSchedule;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Queue;

beforeEach(function () {
    Queue::fake();
    $this->owner = User::factory()->create();
    $this->workspace = Workspace::factory()->create(['account_id' => $this->owner->account_id, 'user_id' => $this->owner->id]);
    $this->workspace->members()->attach($this->owner->id, membershipPivot('admin'));
    $this->owner->update(['current_workspace_id' => $this->workspace->id]);
    $this->requester = workspaceMember($this->workspace, 'approval');
    $this->channel = SocialAccount::factory()->linkedin()->create([
        'workspace_id' => $this->workspace->id,
        'timezone' => 'UTC',
        'posting_schedule' => PostingSchedule::empty()->withTime(1, '09:00')->withTime(4, '09:00'),
    ]);
    $this->ownerHeaders = ['Authorization' => 'Bearer '.passportToken($this->owner, $this->workspace)];
    $this->requesterHeaders = ['Authorization' => 'Bearer '.passportToken($this->requester, $this->workspace)];
});

function approvalApiRequest(object $test): Post
{
    return CreatePosts::execute($test->workspace, $test->requester, [
        'status' => 'scheduled',
        'queue' => 'next',
        'content' => 'API approval',
        'media' => [],
        'destinations' => [[
            'social_account_id' => $test->channel->id,
            'content_type' => ContentType::LinkedInPost->value,
            'meta' => [],
        ]],
    ])->sole();
}

test('a workspace approver receives 403 on API review decisions', function () {
    $request = approvalApiRequest($this);

    $this->withHeaders($this->ownerHeaders)
        ->postJson(route('api.posts.approve', $request), postApprovalPayload($request))
        ->assertForbidden()
        ->assertJsonPath('message', __('posts.approvals.errors.human_review_required'));

    $this->withHeaders($this->ownerHeaders)
        ->postJson(route('api.posts.reject', $request), ['review_revision' => $request->review_revision, 'reason' => 'Revise the introduction.'])
        ->assertForbidden()
        ->assertJsonPath('message', __('posts.approvals.errors.human_review_required'));

    $this->assertDatabaseMissing('post_reviews', ['post_id' => $request->id]);
});

test('a member who needs approval cannot approve through the api', function () {
    $request = approvalApiRequest($this);

    $this->withHeaders($this->requesterHeaders)
        ->postJson(route('api.posts.approve', $request))
        ->assertForbidden();

    expect($request->fresh()->status)->toBe(PostStatus::PendingApproval);
});

test('an API approval for a draft still returns 403', function () {
    $request = approvalApiRequest($this);
    $request->update(['status' => PostStatus::Draft]);

    $this->withHeaders($this->ownerHeaders)
        ->postJson(route('api.posts.approve', $request))
        ->assertForbidden()
        ->assertJsonPath('message', __('posts.approvals.errors.human_review_required'));
});

test('API approval returns 403 without taking the review lock', function () {
    $request = approvalApiRequest($this);
    Cache::partialMock()->shouldReceive('lock')->with("post-approval:{$request->id}", PostApproval::LOCK_SECONDS)->never();

    $this->withHeaders($this->ownerHeaders)
        ->postJson(route('api.posts.approve', $request))
        ->assertForbidden()
        ->assertJsonPath('message', __('posts.approvals.errors.human_review_required'));

    expect($request->fresh()->status)->toBe(PostStatus::PendingApproval);
});

test('API rejection returns 403 without taking the review lock', function () {
    $request = approvalApiRequest($this);
    Cache::partialMock()->shouldReceive('lock')->with("post-approval:{$request->id}", PostApproval::LOCK_SECONDS)->never();

    $this->withHeaders($this->ownerHeaders)
        ->postJson(route('api.posts.reject', $request))
        ->assertForbidden()
        ->assertJsonPath('message', __('posts.approvals.errors.human_review_required'));

    expect($request->fresh()->status)->toBe(PostStatus::PendingApproval);
});
