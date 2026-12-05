<?php

declare(strict_types=1);

use App\Models\Media;
use App\Models\User;
use App\Models\Workspace;
use Illuminate\Support\Facades\Storage;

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
    $url = 'http://127.0.0.1:8946'.$media->url;

    $this->get($url)->assertNotFound();
    $this->actingAs($owner)->get($url, ['Range' => 'bytes=0-3'])
        ->assertStatus(206)->assertHeader('Content-Type', 'video/mp4')->assertHeader('Content-Range', 'bytes 0-3/18');
    $this->get($url.'?signature=invalid')->assertForbidden();

    $stranger = User::factory()->create();
    $this->actingAs($stranger)->get($url)->assertNotFound();
});
