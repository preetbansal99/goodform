<?php

declare(strict_types=1);

use App\Models\AnalyticsPublication;
use App\Models\AnalyticsPublicationDailySnapshot;
use App\Models\SocialAccount;
use App\Models\Workspace;
use Illuminate\Support\Facades\Queue;

test('opening the Instagram experiment keeps its source in Brain Studio', function () {
    Queue::fake();
    $workspace = Workspace::factory()->create();
    $member = workspaceMember($workspace, 'admin');
    $channel = SocialAccount::factory()->instagram()->for($workspace)->create();
    $post = AnalyticsPublication::factory()->create([
        'workspace_id' => $workspace->id, 'social_account_id' => $channel->id,
        'excerpt' => 'Three campus library tips', 'content_type' => 'carousel',
    ]);
    AnalyticsPublicationDailySnapshot::factory()->create(['publication_id' => $post->id, 'views_count' => 127]);
    $this->actingAs($member);
    visit(route('app.goodform'))->assertSee('Three campus library tips')
        ->click('Prepare a brief from this post')
        ->assertSee('Post to study')
        ->assertValue('select:has(option[value="'.$post->id.'"])', $post->id)
        ->assertDontSee('NaN')
        ->assertNoJavaScriptErrors();
});
