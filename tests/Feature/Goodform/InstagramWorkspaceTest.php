<?php

declare(strict_types=1);

use App\Actions\Analytics\BuildInstagramWorkspace;
use App\Enums\Analytics\PublicationContentType;
use App\Models\AnalyticsPublication;
use App\Models\AnalyticsPublicationDailySnapshot;
use App\Models\SocialAccount;
use App\Models\Workspace;
use Illuminate\Support\Facades\Queue;

test('the Instagram overview shows unscored posts, time-limited Stories and the source for its next experiment', function () {
    Queue::fake();
    $workspace = Workspace::factory()->create();
    $channel = SocialAccount::factory()->instagram()->for($workspace)->create();
    $base = ['workspace_id' => $workspace->id, 'social_account_id' => $channel->id];
    $post = AnalyticsPublication::factory()->create($base + ['content_type' => PublicationContentType::Carousel]);
    AnalyticsPublicationDailySnapshot::factory()->create(['publication_id' => $post->id, 'views_count' => 127, 'saves_count' => 0]);
    AnalyticsPublication::factory()->create($base + ['provider_published_at' => now()->subHour(), 'content_type' => PublicationContentType::Story]);
    AnalyticsPublication::factory()->create($base + ['provider_published_at' => now()->subDays(2), 'content_type' => PublicationContentType::Story]);
    AnalyticsPublication::factory()->create($base);
    $overview = app(BuildInstagramWorkspace::class)->execute($workspace, $channel->id);
    expect($overview['active_count'])->toBe(1)
        ->and($overview['stories'])->toHaveCount(2)
        ->and($overview['feed_count'])->toBe(2)
        ->and($overview['experiment']['source']['id'])->toBe($post->id)
        ->and($overview['experiment']['source']['saves'])->toBe(0)
        ->and($overview['experiment']['measured_count'])->toBe(1);
    $this->actingAs(workspaceMember(Workspace::factory()->create()))->get(route('app.goodform', ['channel' => $channel->id]))->assertNotFound();
});
