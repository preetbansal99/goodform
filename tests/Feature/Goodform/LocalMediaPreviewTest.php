<?php

declare(strict_types=1);

use App\Dto\MediaItem;
use App\Enums\PostPlatform\ContentType;
use App\Models\Account;
use App\Models\Media;
use App\Models\SocialAccount;
use App\Models\User;
use App\Models\Workspace;
use App\Support\PostCompositionValidator;
use Illuminate\Support\Arr;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

test('local workspace serves existing private attachment URLs with session authorization and byte ranges', function () {
    config(['goodform_pilot.enabled' => true, 'filesystems.default' => 'local']);
    Storage::fake('local');
    $owner = User::factory()->create();
    $workspace = Workspace::factory()->for($owner, 'owner')->create(['account_id' => $owner->account_id]);
    $workspace->members()->attach($owner->id, membershipPivot('admin'));
    $owner->update(['current_workspace_id' => $workspace->id]);
    $media = Media::factory()->temporaryUpload($workspace)->create([
        'path' => 'media/pilot-check.mp4',
        'mime_type' => 'video/mp4',
    ]);
    Storage::put($media->path, 'example video file');
    $url = 'http://127.0.0.1:8946'.Storage::url($media->path);

    $this->get($url)->assertNotFound();
    $this->actingAs($owner)->get($url, ['Range' => 'bytes=0-3'])
        ->assertStatus(206)->assertHeader('Content-Type', 'video/mp4')->assertHeader('Content-Range', 'bytes 0-3/18');
    $this->get($url.'?signature=invalid')->assertForbidden();

    $stranger = User::factory()->create();
    $this->actingAs($stranger)->get($url)->assertNotFound();
});

test('local pilot uploads return signed MediaResource URLs that serve HTTP 200 and pass PostCompositionValidator after clock drift', function () {
    $root = storage_path('framework/testing/disks/local-signed-preview-'.Str::uuid()->toString());
    File::ensureDirectoryExists($root);

    config([
        'goodform_pilot.enabled' => true,
        'filesystems.default' => 'local',
        'filesystems.disks.local.root' => $root,
    ]);
    Storage::forgetDisk('local');

    try {
        $account = Account::factory()->create();
        $owner = User::factory()->create(['account_id' => $account->id]);
        $account->update(['owner_id' => $owner->id]);
        $workspace = Workspace::factory()->for($owner, 'owner')->create(['account_id' => $account->id]);
        $workspace->members()->attach($owner->id, membershipPivot('admin'));
        $owner->update(['current_workspace_id' => $workspace->id]);
        subscribeAccount($account);

        $channel = SocialAccount::factory()->linkedin()->create(['workspace_id' => $workspace->id]);

        $upload = function (string $fixture, string $fileName) use ($owner): array {
            $content = file_get_contents(base_path("tests/fixtures/{$fixture}"));
            $size = strlen($content);

            return $this->actingAs($owner)->call(
                'POST',
                route('app.media.store-chunked'),
                [],
                [],
                [],
                [
                    'HTTP_CONTENT_RANGE' => 'bytes 0-'.($size - 1)."/{$size}",
                    'HTTP_X_FILE_NAME' => $fileName,
                    'HTTP_X_UPLOAD_ID' => Str::uuid()->toString(),
                    'HTTP_ACCEPT' => 'application/json',
                    'CONTENT_TYPE' => 'application/octet-stream',
                ],
                $content,
            )->assertOk()->json();
        };

        $imageReceipt = $upload('1x1.png', 'photo.png');
        $videoReceipt = $upload('sample.mp4', 'clip.mp4');

        foreach (
            [
                [$imageReceipt, 'image/png'],
                [$videoReceipt, 'video/mp4'],
            ] as [$receipt, $expectedMime]
        ) {
            $signedUrl = $receipt['url'];

            expect($signedUrl)
                ->toContain('/storage/')
                ->toContain('expires=')
                ->toContain('signature=');

            $this->get($signedUrl)
                ->assertOk()
                ->assertHeader('Content-Type', $expectedMime);

            $this->actingAs($owner)->get($signedUrl)
                ->assertOk()
                ->assertHeader('Content-Type', $expectedMime);

            $unsignedPath = parse_url($signedUrl, PHP_URL_PATH);

            $this->withServerVariables(['HTTP_HOST' => 'example.test'])
                ->get("http://example.test{$unsignedPath}")
                ->assertForbidden();

            $this->get($signedUrl.'tampered')
                ->assertForbidden();
        }

        config(['goodform_pilot.enabled' => false]);
        $imagePath = parse_url($imageReceipt['url'], PHP_URL_PATH);
        $this->get("http://127.0.0.1:8946{$imagePath}")->assertForbidden();

        config(['goodform_pilot.enabled' => true]);

        $this->travel(5)->seconds();

        $tile = Arr::except($imageReceipt, ['done']);

        $this->actingAs($owner)->post(route('app.posts.store'), [
            'status' => 'draft',
            'content' => 'Signed local upload after 5 seconds',
            'media' => [$tile],
            'destinations' => [[
                'social_account_id' => $channel->id,
                'content_type' => ContentType::LinkedInPost->value,
            ]],
        ])->assertSessionHasNoErrors();

        $videoMedia = Media::query()->findOrFail($videoReceipt['id']);
        $tamperedItem = MediaItem::fromMedia($videoMedia)->toArray();
        $tamperedItem['url'] = $videoReceipt['url'].'tampered';

        try {
            PostCompositionValidator::validate($workspace, $owner, [
                'status' => 'draft',
                'content' => 'Tampered signed URL',
                'media' => [$tamperedItem],
                'destinations' => [[
                    'social_account_id' => $channel->id,
                    'content_type' => ContentType::LinkedInPost->value,
                    'meta' => [],
                ]],
            ]);
            test()->fail('Tampered signed URL was accepted.');
        } catch (ValidationException $exception) {
            expect($exception->errors())->toHaveKey('destinations.0.media.0.url');
        }
    } finally {
        Storage::forgetDisk('local');
        File::deleteDirectory($root);
    }
});

test('media url uses Storage::url() without RuntimeException on public and r2 disks', function (string $disk, string $baseUrl) {
    config([
        'filesystems.default' => $disk,
        "filesystems.disks.{$disk}.url" => $baseUrl,
    ]);
    Storage::fake($disk, ['url' => $baseUrl]);

    $workspace = Workspace::factory()->create();
    $media = Media::factory()->temporaryUpload($workspace)->create([
        'path' => 'media/public-check.jpg',
        'mime_type' => 'image/jpeg',
    ]);

    expect(Media::usesLocalTemporaryUrl())->toBeFalse()
        ->and($media->url)->toBe(Storage::disk($disk)->url($media->path))
        ->and($media->url)->toBe("{$baseUrl}/{$media->path}")
        ->and($media->url)->not->toContain('signature=')
        ->and($media->url)->not->toContain('expires=')
        ->and($media->url)->not->toContain('expiration=');
})->with([
    'public disk' => ['public', 'http://localhost/storage'],
    'r2 disk' => ['r2', 'https://cdn.example.com'],
]);
