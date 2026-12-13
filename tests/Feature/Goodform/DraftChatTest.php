<?php

declare(strict_types=1);

use App\Enums\Post\Status;
use App\Models\GoodformChatGptConnection;
use App\Models\Post;
use App\Models\SocialAccount;
use App\Models\User;
use App\Models\Workspace;
use App\Services\ChatGptPlan;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;

beforeEach(function () {
    config(['app.url' => 'http://127.0.0.1:8946', 'goodform_brain.chatgpt_plan' => true]);
    Storage::fake();
    $user = User::factory()->create();
    $workspace = Workspace::factory()->for($user, 'owner')->create(['account_id' => $user->account_id]);
    $workspace->members()->attach($user->id, membershipPivot('admin'));
    $user->update(['current_workspace_id' => $workspace->id]);
    $this->actingAs($user);
    $this->channel = SocialAccount::factory()->for($workspace)->instagram()->create();
    $this->connection = GoodformChatGptConnection::create(['workspace_id' => $workspace->id, 'user_id' => $user->id, 'registration' => ['scopes' => ['chatgpt.tokens.use.direct'], 'refresh_token' => 'test', 'model' => 'first', 'client_id' => 'client']]);
    $this->connection->forceFill(['permissions' => ['agent' => true, 'writing' => true]])->save();
    $this->plan = $this->partialMock(ChatGptPlan::class);
    $this->plan->shouldReceive('availableModels')->andReturn(['first', 'second']);
    $this->input = ['chat_id' => (string) Str::uuid(), 'request_id' => (string) Str::uuid(), 'turn_count' => 0, 'channel_id' => $this->channel->id, 'message' => 'Make a carousel', 'model' => 'second'];
});

test('chat saves real slides, scopes a follow-up edit and makes retries idempotent', function () {
    $this->plan->shouldReceive('generate')->twice()->withArgs(fn ($c, $id, $model) => $model === 'second')->andReturn(
        ['action' => 'create_carousel', 'message' => 'Here is the carousel.', 'slides' => ['First slide', 'Second slide', 'Third slide'], 'caption' => 'Hello campus', 'slide_number' => 0],
        ['action' => 'edit_slide', 'message' => 'Here is the shorter line.', 'slides' => ['One clear idea'], 'caption' => '', 'slide_number' => 2]
    );
    $url = route('goodform.chat.send');
    $result = $this->postJson($url, $this->input)->assertOk();
    $post = Post::findOrFail($result->json('post_id'));
    $before = $post->media;
    expect($post->status)->toBe(Status::Draft)->and($before)->toHaveCount(3);
    foreach ($before as $item) {
        Storage::assertExists($item['path']);
    }
    $edit = [...$this->input, 'post_id' => $post->id, 'message' => 'Shorten slide two', 'turn_count' => 1, 'request_id' => (string) Str::uuid()];
    $this->postJson($url, $edit)->assertOk()->assertJsonPath('turns.1.change', 'Saved slide 2');
    $this->postJson($url, $edit)->assertOk()->assertJsonCount(2, 'turns');
    $post->refresh();
    expect($post->media[0]['id'])->toBe($before[0]['id'])->and($post->media[2]['id'])->toBe($before[2]['id'])
        ->and($post->media[1]['id'])->not->toBe($before[1]['id'])->and($post->media[1]['meta']['slide_text'])->toBe('One clear idea')
        ->and($post->content)->toBe('Hello campus')->and($post->status)->toBe(Status::Draft);
    $this->postJson(route('goodform.chat.undo', $this->input['chat_id']), ['request_id' => $edit['request_id']])->assertOk()->assertJsonPath('turns.1.change', 'Edit undone');
    expect($post->refresh()->media[1]['path'])->toBe($before[1]['path']);
    Storage::assertExists($before[1]['path']);

});

test('chat requires saved permissions and rejects an unlisted model', function () {
    $this->plan->shouldNotReceive('generate');
    $this->postJson(route('goodform.chat.send'), [...$this->input, 'model' => 'unlisted'])->assertUnprocessable();
    $this->connection->forceFill(['permissions' => ['agent' => false, 'writing' => true]])->save();
    $this->postJson(route('goodform.chat.send'), $this->input)->assertForbidden();
});

test('chat refuses a non-draft and a draft in another workspace before inference', function () {
    $this->plan->shouldNotReceive('generate');
    $post = Post::factory()->create(['workspace_id' => $this->channel->workspace_id, 'status' => Status::PendingApproval]);
    $this->postJson(route('goodform.chat.send'), [...$this->input, 'post_id' => $post->id])->assertConflict();
    $other = Post::factory()->create();
    $this->postJson(route('goodform.chat.send'), [...$this->input, 'post_id' => $other->id])->assertNotFound();
});
