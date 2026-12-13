<?php

declare(strict_types=1);

use App\Dto\MediaItem;
use App\Enums\Post\Status as PostStatus;
use App\Enums\PostPlatform\ContentType;
use App\Enums\SocialAccount\Platform;
use App\Exceptions\Social\ErrorCategory;
use App\Exceptions\Social\InstagramPublishException;
use App\Exceptions\TokenExpiredException;
use App\Jobs\PublishToSocialPlatform;
use App\Models\Media;
use App\Models\Post;
use App\Models\SocialAccount;
use App\Models\Workspace;
use App\Services\Media\MediaOptimizer;
use App\Services\Social\InstagramPublisher;
use Database\Factories\PostFactory;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Storage;

beforeEach(function () {
    $this->workspace = Workspace::factory()->create();
    $this->socialAccount = SocialAccount::factory()->create([
        'workspace_id' => $this->workspace->id,
        'platform' => Platform::Instagram,
        'platform_user_id' => '12345678',
        'access_token' => 'test-token',
    ]);
    $this->post = Post::factory()->forAccount($this->socialAccount)->create([
        'content' => 'Test caption',
        'content_type' => ContentType::InstagramFeed,
    ]);
    $this->post->setRelation('socialAccount', $this->socialAccount);
});

test('instagram publisher throws exception when no media', function () {
    $publisher = new InstagramPublisher;

    expect(fn () => $publisher->publish($this->post))
        ->toThrow(Exception::class, 'Instagram requires at least one image or video.');
});

test('instagram publisher publishes single image', function () {
    Http::fake([
        '*/12345678/media' => Http::response(['id' => 'container-123'], 200),
        '*/container-123*' => Http::response(['status_code' => 'FINISHED'], 200),
        '*/12345678/media_publish' => Http::response(['id' => 'post-123'], 200),
        '*/post-123*' => Http::response(['permalink' => 'https://instagram.com/p/abc123'], 200),
    ]);

    $this->post->update([
        'media' => [
            ['id' => 'test-img', 'path' => 'medias/test.jpg', 'url' => 'https://example.com/medias/test.jpg', 'mime_type' => 'image/jpeg', 'original_filename' => 'test.jpg'],
        ]]);

    $publisher = new InstagramPublisher;
    $result = $publisher->publish($this->post);

    expect($result['id'])->toBe('post-123');
    expect($result['url'])->toBe('https://instagram.com/p/abc123');
});

test('instagram publisher publishes reel', function () {
    $this->post->update(['content_type' => ContentType::InstagramReel]);

    Http::fake([
        '*/12345678/media' => Http::response(['id' => 'container-123'], 200),
        '*/container-123*' => Http::response(['status_code' => 'FINISHED'], 200),
        '*/12345678/media_publish' => Http::response(['id' => 'reel-123'], 200),
        '*/reel-123*' => Http::response(['permalink' => 'https://instagram.com/reel/abc123'], 200),
    ]);

    $this->post->update([
        'media' => [
            ['id' => 'test-vid', 'path' => 'medias/test.mp4', 'url' => 'https://example.com/medias/test.mp4', 'mime_type' => 'video/mp4', 'original_filename' => 'test.mp4'],
        ]]);

    $publisher = new InstagramPublisher;
    $result = $publisher->publish($this->post);

    expect($result['id'])->toBe('reel-123');
});

test('the Mac pilot uploads an Instagram Reel from local bytes', function (Platform $platform, array $meta, string $version) {
    config(['goodform_pilot.enabled' => true, 'filesystems.default' => 'local']);
    Storage::fake('local');
    $this->socialAccount->update(['platform' => $platform, 'meta' => $meta]);
    $this->post->update(['platform' => $platform, 'content_type' => ContentType::InstagramReel]);
    $asset = Media::factory()->ownedByPost($this->post)->create(['path' => 'media/pilot.mp4', 'mime_type' => 'video/mp4']);
    Storage::put($asset->path, 'pilot-video');
    $this->post->update(['media' => [MediaItem::fromMedia($asset)->toArray()]]);

    $uploadUrl = "https://rupload.facebook.com/ig-api-upload/{$version}/5678";
    Http::fake([
        "https://graph.facebook.com/{$version}/12345678/media" => Http::response(['id' => '5678']),
        $uploadUrl => function ($request) {
            expect($request->body())->toBe('pilot-video');

            return Http::response(['success' => true]);
        },
        '*/5678?*' => Http::response(['status_code' => 'FINISHED']),
        '*/12345678/media_publish' => Http::response(['id' => 'reel-123']),
        '*/reel-123?*' => Http::response(['permalink' => 'https://instagram.com/reel/abc123']),
    ]);

    $result = (new InstagramPublisher)->publish($this->post);

    expect($result['id'])->toBe('reel-123');
    Http::assertSent(fn ($request) => str_ends_with($request->url(), '/media')
        && $request['upload_type'] === 'resumable' && ! isset($request['video_url']));
    Http::assertSent(fn ($request) => $request->url() === $uploadUrl
        && $request->hasHeader('file_size', (string) strlen('pilot-video')));
})->with([
    'Facebook Login' => [Platform::InstagramFacebook, [], 'v25.0'],
    'Unified Login' => [Platform::Instagram, ['instagram_unified_business_id' => '4009'], 'v27.0'],
]);

test('instagram publisher publishes story', function () {
    Storage::fake(config('filesystems.default'), ['url' => 'https://cdn.goodform-test.com/storage']);
    $this->post->update(['content_type' => ContentType::InstagramStory]);

    $mockOptimizer = Mockery::mock(MediaOptimizer::class);
    $mockOptimizer->shouldReceive('fitToCanvas')->once()->with(Mockery::type('string'), 1080, 1920)->andReturnUsing(function (string $tempFile) {
        $out = tempnam(sys_get_temp_dir(), 'ig_fit_');
        copy($tempFile, $out);

        return $out;
    });
    app()->instance(MediaOptimizer::class, $mockOptimizer);

    Http::fake([
        '*/12345678/media' => Http::response(['id' => 'container-123'], 200),
        '*/container-123*' => Http::response(['status_code' => 'FINISHED'], 200),
        '*/12345678/media_publish' => Http::response(['id' => 'story-123'], 200),
        '*/story-123*' => Http::response(['permalink' => 'https://instagram.com/stories/abc123'], 200),
        '*' => Http::response(file_get_contents(__DIR__.'/../../fixtures/1x1.png'), 200, ['Content-Type' => 'image/png']),
    ]);

    $this->post->update([
        'media' => [
            ['id' => 'test-img', 'path' => 'medias/test.jpg', 'url' => 'https://example.com/medias/test.jpg', 'mime_type' => 'image/jpeg', 'original_filename' => 'test.jpg'],
        ]]);

    $publisher = new InstagramPublisher;
    $result = $publisher->publish($this->post);

    expect($result['id'])->toBe('story-123');

    Http::assertSent(function ($request) {
        if (! str_contains($request->url(), '/12345678/media') || str_contains($request->url(), 'media_publish')) {
            return false;
        }
        $imageUrl = (string) data_get($request->data(), 'image_url', '');

        return str_contains($imageUrl, 'social-crops/') && ! str_contains($imageUrl, 'example.com');
    });
});

test('instagram publisher throws token expired exception on oauth error', function () {
    Http::fake([
        '*' => Http::response([
            'error' => [
                'type' => 'OAuthException',
                'code' => 190,
                'message' => 'Invalid OAuth access token',
            ],
        ], 400),
    ]);

    $this->post->update([
        'media' => [
            ['id' => 'test-img', 'path' => 'medias/test.jpg', 'url' => 'https://example.com/medias/test.jpg', 'mime_type' => 'image/jpeg', 'original_filename' => 'test.jpg'],
        ]]);

    $publisher = new InstagramPublisher;

    expect(fn () => $publisher->publish($this->post))
        ->toThrow(TokenExpiredException::class);
});

test('instagram publisher throws exception on api error', function () {
    Http::fake([
        '*' => Http::response([
            'error' => [
                'code' => 100,
                'message' => 'Invalid parameter',
            ],
        ], 400),
    ]);

    $this->post->update([
        'media' => [
            ['id' => 'test-img', 'path' => 'medias/test.jpg', 'url' => 'https://example.com/medias/test.jpg', 'mime_type' => 'image/jpeg', 'original_filename' => 'test.jpg'],
        ]]);

    $publisher = new InstagramPublisher;

    expect(fn () => $publisher->publish($this->post))
        ->toThrow(Exception::class);
});

dataset('unfetchable_instagram_media_urls', [
    'relative storage path' => ['/storage/media/a.jpg'],
    'ipv4 loopback with port' => ['http://127.0.0.1:8946/storage/a.jpg'],
    'localhost' => ['http://localhost/storage/a.jpg'],
    'ipv6 loopback' => ['http://[::1]:8946/storage/a.jpg'],
    'ipv4 unspecified' => ['http://0.0.0.0/a.jpg'],
    'localhost subdomain' => ['http://sub.localhost/a.jpg'],
    'mdns local domain' => ['http://macbook.local/a.jpg'],
    'rfc1918 10/8' => ['http://10.0.0.5/a.jpg'],
    'rfc1918 172.16/12' => ['http://172.16.0.1/a.jpg'],
    'rfc1918 192.168/16' => ['http://192.168.1.10/a.jpg'],
    'link-local metadata' => ['http://169.254.169.254/a.jpg'],
    'ipv6 unique local' => ['http://[fc00::1]/a.jpg'],
    'ipv6 link-local' => ['http://[fe80::1]/a.jpg'],
]);

test('instagram publisher fails fast with MediaFormat on unfetchable URLs without sending HTTP requests', function (string $format, string $badUrl) {
    Http::fake();

    match ($format) {
        'feed_image' => $this->post->update([
            'content_type' => ContentType::InstagramFeed,
            'media' => [[
                'id' => 'test-img',
                'path' => 'medias/a.jpg',
                'url' => $badUrl,
                'mime_type' => 'image/jpeg',
                'original_filename' => 'a.jpg',
            ]],
        ]),
        'story_image' => $this->post->update([
            'content_type' => ContentType::InstagramStory,
            'media' => [[
                'id' => 'test-story-img',
                'path' => 'medias/a.jpg',
                'url' => $badUrl,
                'mime_type' => 'image/jpeg',
                'original_filename' => 'a.jpg',
            ]],
        ]),
        'story_video' => $this->post->update([
            'content_type' => ContentType::InstagramStory,
            'media' => [[
                'id' => 'test-story-vid',
                'path' => 'medias/a.mp4',
                'url' => $badUrl,
                'mime_type' => 'video/mp4',
                'original_filename' => 'a.mp4',
            ]],
        ]),
        'carousel' => $this->post->update([
            'content_type' => ContentType::InstagramFeed,
            'media' => [
                [
                    'id' => 'test-carousel-1',
                    'path' => 'medias/public.jpg',
                    'url' => 'https://cdn.goodform-test.com/medias/public.jpg',
                    'mime_type' => 'image/jpeg',
                    'original_filename' => 'public.jpg',
                ],
                [
                    'id' => 'test-carousel-2',
                    'path' => 'medias/a.jpg',
                    'url' => $badUrl,
                    'mime_type' => 'image/jpeg',
                    'original_filename' => 'a.jpg',
                ],
            ],
        ]),
    };

    try {
        (new InstagramPublisher)->publish($this->post);
        test()->fail('Expected InstagramPublishException for unfetchable media URL.');
    } catch (InstagramPublishException $exception) {
        expect($exception->category)->toBe(ErrorCategory::MediaFormat)
            ->and($exception->userMessage)
            ->toContain('FILESYSTEM_DISK=r2')
            ->toContain('HTTPS tunnel');
    }

    Http::assertNothingSent();
})->with(['feed_image', 'story_image', 'story_video', 'carousel'])->with('unfetchable_instagram_media_urls');

test('instagram publisher unlocks Feed Image, Story, and Carousel in pilot mode when media URLs are public HTTPS', function (string $format) {
    config(['goodform_pilot.enabled' => true, 'filesystems.default' => 'local']);

    if ($format === 'story') {
        Storage::fake('local', ['url' => 'https://cdn.goodform-test.com/storage']);
        $mockOptimizer = Mockery::mock(MediaOptimizer::class);
        $mockOptimizer->shouldReceive('fitToCanvas')->once()->with(Mockery::type('string'), 1080, 1920)->andReturnUsing(function (string $tempFile) {
            $out = tempnam(sys_get_temp_dir(), 'ig_fit_');
            copy($tempFile, $out);

            return $out;
        });
        app()->instance(MediaOptimizer::class, $mockOptimizer);
    }

    Http::fake([
        '*/12345678/media' => Http::sequence()
            ->push(['id' => 'container-1'], 200)
            ->push(['id' => 'container-2'], 200)
            ->push(['id' => 'container-parent'], 200),
        '*/container-*' => Http::response(['status_code' => 'FINISHED'], 200),
        '*/12345678/media_publish' => Http::response(['id' => 'ig-pub-123'], 200),
        '*/ig-pub-123*' => Http::response(['permalink' => 'https://instagram.com/p/pilot123'], 200),
        'https://cdn.goodform-test.com/*' => Http::response(file_get_contents(__DIR__.'/../../fixtures/1x1.png'), 200, ['Content-Type' => 'image/png']),
    ]);

    match ($format) {
        'feed_image' => $this->post->update([
            'content_type' => ContentType::InstagramFeed,
            'media' => [[
                'id' => 'pub-img',
                'path' => 'medias/public.jpg',
                'url' => 'https://cdn.goodform-test.com/medias/public.jpg',
                'mime_type' => 'image/jpeg',
                'original_filename' => 'public.jpg',
            ]],
        ]),
        'story' => $this->post->update([
            'content_type' => ContentType::InstagramStory,
            'media' => [[
                'id' => 'pub-story',
                'path' => 'medias/story.jpg',
                'url' => 'https://cdn.goodform-test.com/medias/story.jpg',
                'mime_type' => 'image/jpeg',
                'original_filename' => 'story.jpg',
            ]],
        ]),
        'carousel' => $this->post->update([
            'content_type' => ContentType::InstagramFeed,
            'media' => [
                [
                    'id' => 'pub-car-1',
                    'path' => 'medias/c1.jpg',
                    'url' => 'https://cdn.goodform-test.com/medias/c1.jpg',
                    'mime_type' => 'image/jpeg',
                    'original_filename' => 'c1.jpg',
                ],
                [
                    'id' => 'pub-car-2',
                    'path' => 'medias/c2.jpg',
                    'url' => 'https://cdn.goodform-test.com/medias/c2.jpg',
                    'mime_type' => 'image/jpeg',
                    'original_filename' => 'c2.jpg',
                ],
            ],
        ]),
    };

    $result = (new InstagramPublisher)->publish($this->post);

    expect($result['id'])->toBe('ig-pub-123');
})->with(['feed_image', 'story', 'carousel']);

test('instagram publisher fails fast with MediaFormat on unfetchable Reel custom cover URLs', function () {
    Http::fake();

    $this->post->update([
        'content_type' => ContentType::InstagramReel,
        'media' => [[
            'id' => 'test-vid',
            'path' => 'medias/test.mp4',
            'url' => 'https://cdn.goodform-test.com/medias/test.mp4',
            'mime_type' => 'video/mp4',
            'original_filename' => 'test.mp4',
            'meta' => [
                'duration' => 10,
                'cover' => [
                    'id' => 'test-cover',
                    'path' => 'medias/cover.jpg',
                    'url' => 'http://127.0.0.1:8946/storage/medias/cover.jpg',
                    'type' => 'image',
                    'mime_type' => 'image/jpeg',
                    'size' => 100000,
                ],
            ],
        ]],
    ]);

    try {
        (new InstagramPublisher)->publish($this->post);
        test()->fail('Expected InstagramPublishException for unfetchable cover_url.');
    } catch (InstagramPublishException $exception) {
        expect($exception->category)->toBe(ErrorCategory::MediaFormat)
            ->and($exception->userMessage)
            ->toContain('FILESYSTEM_DISK=r2');
    }

    Http::assertNothingSent();
});

test('instagram publisher fails fast with MediaFormat on unfetchable PNG Reel custom cover URLs without falling back to thumb_offset', function () {
    Http::fake();

    $this->post->update([
        'content_type' => ContentType::InstagramReel,
        'media' => [[
            'id' => 'test-vid',
            'path' => 'medias/test.mp4',
            'url' => 'https://cdn.goodform-test.com/medias/test.mp4',
            'mime_type' => 'video/mp4',
            'original_filename' => 'test.mp4',
            'meta' => [
                'duration' => 10,
                'cover_offset_ms' => 1500,
                'cover' => [
                    'id' => 'test-cover-png',
                    'path' => 'medias/cover.png',
                    'url' => 'http://127.0.0.1:8946/storage/medias/cover.png',
                    'type' => 'image',
                    'mime_type' => 'image/png',
                    'size' => 100000,
                ],
            ],
        ]],
    ]);

    try {
        (new InstagramPublisher)->publish($this->post);
        test()->fail('Expected InstagramPublishException for unfetchable PNG cover_url.');
    } catch (InstagramPublishException $exception) {
        expect($exception->category)->toBe(ErrorCategory::MediaFormat)
            ->and($exception->userMessage)
            ->toContain('FILESYSTEM_DISK=r2');
    }

    Http::assertNothingSent();
});

test('PublishToSocialPlatform with PostFactory::markApproved fails fast on loopback URLs in pilot mode', function () {
    config(['goodform_pilot.enabled' => true, 'filesystems.default' => 'local']);

    $account = SocialAccount::factory()->instagram()->create([
        'workspace_id' => $this->workspace->id,
        'platform_user_id' => '99887766',
        'access_token' => 'test-token',
    ]);

    Http::fake();

    $loopbackPost = Post::factory()->forAccount($account, ContentType::InstagramFeed)->publishing()->create([
        'content' => 'Loopback post',
        'media' => [[
            'id' => 'loopback-img',
            'path' => 'media/loopback.jpg',
            'url' => 'http://127.0.0.1:8946/storage/media/loopback.jpg',
            'type' => 'image',
            'mime_type' => 'image/jpeg',
            'original_filename' => 'loopback.jpg',
            'meta' => ['width' => 1080, 'height' => 1080],
        ]],
    ]);
    PostFactory::markApproved($loopbackPost->fresh());

    (new PublishToSocialPlatform($loopbackPost->fresh()))->handle();

    $loopbackPost->refresh();
    expect($loopbackPost->status)->toBe(PostStatus::Failed)
        ->and(data_get($loopbackPost->error_context, 'category'))->toBe(ErrorCategory::MediaFormat->value);
    Http::assertNothingSent();
});

test('PublishToSocialPlatform with PostFactory::markApproved publishes public HTTPS URLs in pilot mode', function () {
    config(['goodform_pilot.enabled' => true, 'filesystems.default' => 'local']);

    $account = SocialAccount::factory()->instagram()->create([
        'workspace_id' => $this->workspace->id,
        'platform_user_id' => '99887766',
        'access_token' => 'test-token',
    ]);

    Http::fake([
        '*/99887766/media' => Http::response(['id' => 'container-ok'], 200),
        '*/container-ok*' => Http::response(['status_code' => 'FINISHED'], 200),
        '*/99887766/media_publish' => Http::response(['id' => 'pub-ok'], 200),
        '*/pub-ok*' => Http::response(['permalink' => 'https://instagram.com/p/ok123'], 200),
    ]);

    $publicPost = Post::factory()->forAccount($account, ContentType::InstagramFeed)->publishing()->create([
        'content' => 'Public URL post',
        'media' => [[
            'id' => 'public-img',
            'path' => 'media/public.jpg',
            'url' => 'https://cdn.goodform-test.com/media/public.jpg',
            'type' => 'image',
            'mime_type' => 'image/jpeg',
            'original_filename' => 'public.jpg',
            'meta' => ['width' => 1080, 'height' => 1080],
        ]],
    ]);
    PostFactory::markApproved($publicPost->fresh());

    (new PublishToSocialPlatform($publicPost->fresh()))->handle();

    $publicPost->refresh();
    expect($publicPost->status)->toBe(PostStatus::Published)
        ->and($publicPost->platform_post_id)->toBe('pub-ok');
});
