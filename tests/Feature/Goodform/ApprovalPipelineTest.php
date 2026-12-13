<?php

declare(strict_types=1);

use App\Enums\PostPlatform\ContentType;
use App\Jobs\Analytics\BootstrapAccountAnalytics;
use App\Jobs\Analytics\CollectAccountDailySnapshot;
use App\Models\Post;
use App\Models\SocialAccount;
use App\Models\User;
use App\Models\Workspace;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Str;
use Inertia\Testing\AssertableInertia;

beforeEach(function () {
    Queue::fake([BootstrapAccountAnalytics::class, CollectAccountDailySnapshot::class]);

    $this->owner = User::factory()->create(['timezone' => 'UTC']);
    $this->workspace = Workspace::factory()->create([
        'account_id' => $this->owner->account_id,
        'user_id' => $this->owner->id,
    ]);
    $this->workspace->members()->attach($this->owner->id, membershipPivot('admin'));
    $this->owner->update(['current_workspace_id' => $this->workspace->id]);
    $this->channel = SocialAccount::factory()->instagram()->create([
        'workspace_id' => $this->workspace->id,
        'timezone' => 'UTC',
    ]);
});

test('approvals tab and board serialize all PostApproval digest meta and media fields', function () {
    $expectedMeta = [
        'collaborators' => ['collab_one', 'collab_two'],
        'audio' => [
            'id' => 'audio-123',
            'title' => 'Studio Beat',
            'artist' => 'Creator',
            'audio_volume' => 80,
            'video_volume' => 100,
        ],
        'trial_graduation' => 'manual',
        'is_ai_generated' => true,
        'share_to_feed' => true,
        'thread_replies' => [
            ['text' => 'First comment in thread'],
        ],
    ];

    $expectedMediaMeta = [
        'alt_text' => 'Creator recording at a sunlit studio desk',
        'user_tags' => [
            ['username' => 'tagged_friend', 'x' => 0.4, 'y' => 0.6],
        ],
    ];

    $post = Post::factory()->forAccount($this->channel, ContentType::InstagramReel)->pendingApproval()->create([
        'user_id' => $this->owner->id,
        'content' => 'Reel caption for review',
        'meta' => $expectedMeta,
        'media' => [[
            'id' => (string) Str::uuid(),
            'type' => 'image',
            'url' => 'https://example.com/studio.jpg',
            'path' => 'media/studio.jpg',
            'mime_type' => 'image/jpeg',
            'meta' => $expectedMediaMeta,
        ]],
    ]);

    $assertCard = function (array $card) use ($post, $expectedMeta, $expectedMediaMeta): void {
        expect(data_get($card, 'id'))->toBe($post->id)
            ->and(data_get($card, 'meta.collaborators'))->toEqual($expectedMeta['collaborators'])
            ->and(data_get($card, 'meta.audio'))->toEqual($expectedMeta['audio'])
            ->and(data_get($card, 'meta.trial_graduation'))->toBe($expectedMeta['trial_graduation'])
            ->and(data_get($card, 'meta.is_ai_generated'))->toBeTrue()
            ->and(data_get($card, 'meta.share_to_feed'))->toBeTrue()
            ->and(data_get($card, 'meta.thread_replies'))->toEqual($expectedMeta['thread_replies'])
            ->and(data_get($card, 'media.0.meta.alt_text'))->toBe($expectedMediaMeta['alt_text'])
            ->and(data_get($card, 'media.0.meta.user_tags'))->toEqual($expectedMediaMeta['user_tags']);
    };

    $this->actingAs($this->owner)
        ->get(route('app.posts.index', ['tab' => 'approvals']))
        ->assertOk()
        ->assertInertia(fn (AssertableInertia $page) => $page
            ->where('tab', 'approvals')
            ->loadDeferredProps(function (AssertableInertia $reload) use ($assertCard): void {
                $cards = data_get($reload->toArray(), 'props.posts.data', []);
                expect($cards)->toHaveCount(1);
                $assertCard($cards[0]);
            }));

    $this->actingAs($this->owner)
        ->get(route('app.posts.board'))
        ->assertOk()
        ->assertInertia(fn (AssertableInertia $page) => $page
            ->loadDeferredProps(function (AssertableInertia $reload) use ($assertCard): void {
                $cards = data_get($reload->toArray(), 'props.columns.approvals.data', []);
                expect($cards)->toHaveCount(1);
                $assertCard($cards[0]);
            }));
});
