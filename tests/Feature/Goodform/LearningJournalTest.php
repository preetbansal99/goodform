<?php

declare(strict_types=1);

use App\Actions\Analytics\BuildGoodformLearning;
use App\Actions\Analytics\WritePublicationDailySnapshot;
use App\Dto\Analytics\MetricValue;
use App\Dto\Analytics\PublicationMetricObservation;
use App\Enums\Analytics\MetricAvailability;
use App\Enums\Analytics\MetricKey;
use App\Enums\Analytics\MetricPrecision;
use App\Enums\Analytics\MetricTimeBasis;
use App\Enums\Analytics\MetricUnit;
use App\Enums\Analytics\PublicationContentType;
use App\Enums\Post\PublishStatus;
use App\Enums\Post\Status;
use App\Models\AnalyticsPublication;
use App\Models\Post;
use App\Models\SocialAccount;
use App\Models\User;
use App\Models\Workspace;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\Queue;

function goodformViews(AnalyticsPublication $publication, CarbonImmutable $at, int $views): void
{
    app(WritePublicationDailySnapshot::class)->handle($publication, new PublicationMetricObservation(
        $at->startOfDay(),
        [new MetricValue(MetricKey::Views, $views, MetricUnit::Count, MetricTimeBasis::Lifetime, MetricPrecision::Exact, MetricAvailability::Available)],
        providerObservedAt: $at,
        collectedAt: $at,
    ));
}

test('the learning journal freezes an account-specific baseline and uses a reading near the planned time', function () {
    Queue::fake();
    $this->travelTo(CarbonImmutable::parse('2026-11-26 10:00:00Z'));
    $owner = User::factory()->create();
    $workspace = Workspace::factory()->for($owner, 'owner')->create(['account_id' => $owner->account_id]);
    $workspace->members()->attach($owner->id, membershipPivot('admin'));
    $owner->update(['current_workspace_id' => $workspace->id]);

    $channel = SocialAccount::factory()->threads()->for($workspace)->create();
    $otherChannel = SocialAccount::factory()->threads()->for($workspace)->create();
    $post = Post::factory()->forAccount($channel)->approved()->create([
        'user_id' => $owner->id,
        'content' => 'Lead with the result.',
    ]);

    $previously = CarbonImmutable::now()->subDays(7);

    foreach ([100, 200, 300, 3000] as $views) {
        $account = $views === 3000 ? $otherChannel : $channel;
        $prior = AnalyticsPublication::factory()->create([
            'workspace_id' => $workspace->id,
            'social_account_id' => $account->id,
            'platform' => $account->platform,
            'content_type' => PublicationContentType::Text,
            'provider_published_at' => $previously,
        ]);

        goodformViews($prior, $previously->addHours(24), $views);
    }

    $payload = [
        'post_id' => $post->id,
        'review_revision' => $post->review_revision,
        'factor' => 'Result-first opening',
        'hypothesis' => 'An example first will improve early views.',
        'metric' => 'views',
        'window_hours' => 24,
        'target_lift' => 20,
    ];
    $this->actingAs($owner)->post(route('app.goodform.learning.store'), $payload)
        ->assertRedirect(route('app.goodform.learning'))
        ->assertSessionHasNoErrors();

    $learning = app(BuildGoodformLearning::class);
    $result = $learning->report($workspace)[0];
    expect($result['status'])->toBe('planned')
        ->and($result['baseline_count'])->toBe(3)
        ->and($result['baseline_value'])->toEqual(200);

    $published = CarbonImmutable::now();
    $post->forceFill([
        'status' => Status::Published,
        'publish_status' => PublishStatus::Published,
        'published_at' => $published,
    ])->save();

    $publication = AnalyticsPublication::factory()->create([
        'workspace_id' => $workspace->id,
        'social_account_id' => $channel->id,
        'platform' => $channel->platform,
        'content_type' => PublicationContentType::Text,
        'provider_published_at' => $published,
        'post_id' => $post->id,
    ]);

    goodformViews($publication, $published->addHours(26), 900);
    expect($learning->report($workspace)[0]['status'])->toBe('awaiting');

    goodformViews($publication, $published->addHours(24), 250);
    goodformViews($publication, $published->addHours(24), 700);
    $result = $learning->report($workspace)[0];

    expect($result['status'])->toBe('above_target')
        ->and($result['baseline_value'])->toEqual(200)
        ->and($result['observed_value'])->toBe(250)
        ->and($result['lift_percent'])->toBe(25.0)
        ->and($learning->memory($workspace->id, $channel->id, PublicationContentType::Text))->toHaveCount(1)
        ->and($learning->memory($workspace->id, $otherChannel->id, PublicationContentType::Text))->toBe([]);
});
