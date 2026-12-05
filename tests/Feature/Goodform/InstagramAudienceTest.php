<?php

declare(strict_types=1);

use App\Actions\Analytics\RefreshInstagramAudience;
use App\Actions\Goodform\BuildInstagramAudience;
use App\Enums\SocialAccount\Status;
use App\Models\SocialAccount;
use App\Models\User;
use App\Models\Workspace;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use Inertia\Testing\AssertableInertia as Assert;

function instagramAudienceWorkspace(): array
{
    $owner = User::factory()->create();
    $workspace = Workspace::factory()->for($owner, 'owner')->create(['account_id' => $owner->account_id]);
    $workspace->members()->attach($owner->id, membershipPivot('admin'));
    $owner->update(['current_workspace_id' => $workspace->id]);
    $channel = SocialAccount::factory()->for($workspace)->instagram()->create([
        'scopes' => ['instagram_business_basic', 'instagram_business_manage_insights'],
        'platform_user_id' => '12345', 'token_expires_at' => now()->addMonth(),
    ]);

    return [$owner, $workspace, $channel];
}

function goodformDemographics(string $dimension, array $values): array
{
    $rows = [];
    foreach ($values as $label => $value) {
        $rows[] = ['dimension_values' => [$label], 'value' => $value];
    }

    return ['data' => [['name' => 'follower_demographics', 'total_value' => ['breakdowns' => [[
        'dimension_keys' => [$dimension], 'results' => $rows,
    ]]]]]];
}

test('audience refresh shows real counts, guards provider cooldown and keeps failed reads distinct from zero', function () {
    [$owner, $workspace, $channel] = instagramAudienceWorkspace();
    $second = false;
    Http::fake(function (Request $request) use (&$second, $channel) {
        expect($request->method())->toBe('GET')
            ->and($request->url())->toStartWith("{$channel->graphApiUrl()}/12345/insights?")
            ->and($request['metric'])->toBe('follower_demographics')
            ->and($request['timeframe'])->toBe('this_month')
            ->and($request['period'])->toBe('lifetime')
            ->and($request['metric_type'])->toBe('total_value');
        if ($second) {
            return Http::response(['error' => ['code' => 80002]], 400, ['Retry-After' => 3600]);
        }

        return $request['breakdown'] === 'country'
            ? Http::response(goodformDemographics('country', ['GB' => 0, 'IN' => 2850]))
            : Http::response(['error' => ['code' => 3006]], 400);
    });

    $this->actingAs($owner)->get(route('goodform.audience.index'))->assertOk();
    Http::assertNothingSent();
    $this->post(route('goodform.audience.refresh', $channel))->assertRedirect();
    $this->post(route('goodform.audience.refresh', $channel), ['manual' => true])->assertRedirect();
    Http::assertSentCount(2);
    $this->get(route('goodform.audience.index'))->assertInertia(fn (Assert $p) => $p
        ->component('goodform/Audience')->where('channelId', $channel->id)
        ->where('audience.snapshot.groups.country.values.0.count', 2850)
        ->where('audience.snapshot.groups.country.values.1.count', 0)
        ->where('audience.snapshot.groups.age.status', 'ineligible')
        ->missing('audience.snapshot.groups.age.values')
    );
    expect(BuildInstagramAudience::brainEvidence($workspace, $channel->fresh())['audience']['groups'])->toHaveKeys(['country'])->not->toHaveKey('age');
    $this->travel(16)->minutes();
    $second = true;
    app(RefreshInstagramAudience::class)->execute($channel, true);
    $this->travel(16)->minutes();
    app(RefreshInstagramAudience::class)->execute($channel, true);
    Http::assertSentCount(3);
    $state = BuildInstagramAudience::snapshot($channel->fresh());
    expect($state['groups']['country']['status'])->toBe('rate_limited')
        ->and($state['groups']['country']['values'][0]['count'])->toBe(2850)
        ->and(BuildInstagramAudience::brainEvidence($workspace, $channel->fresh())['audience'])->toBeNull();
});

test('missing insight permission skips provider calls and explains unavailable segments', function () {
    [$owner, , $channel] = instagramAudienceWorkspace();
    $channel->update(['scopes' => ['instagram_business_basic']]);
    Http::fake();
    $this->actingAs($owner)->post(route('goodform.audience.refresh', $channel))->assertRedirect();
    Http::assertNothingSent();
    expect(BuildInstagramAudience::snapshot($channel->fresh())['groups']['age']['status'])->toBe('permission');
});

test('watchlist and manually described Highlights belong only to the chosen workspace and Instagram channel', function () {
    [$owner, $workspace, $channel] = instagramAudienceWorkspace();
    [, $otherWorkspace, $foreign] = instagramAudienceWorkspace();
    $localSecond = SocialAccount::factory()->for($workspace)->instagram()->create();
    $store = route('goodform.audience.references.store', $channel);
    $this->actingAs($owner)->post($store, ['kind' => 'account', 'label' => '@Campus.CLUB', 'note' => 'Show behind-the-scenes tours.'])->assertRedirect();
    $this->post($store, ['kind' => 'account', 'label' => 'campus.club', 'note' => 'Short lab tours.'])->assertRedirect();
    $this->post($store, ['kind' => 'highlight', 'label' => 'Open Day', 'note' => 'Answers to first-year questions.'])->assertRedirect();
    $this->post($store, ['kind' => 'highlight', 'label' => 'Empty'])->assertSessionHasErrors('note');
    $this->post($store, ['kind' => 'account', 'label' => 'https://example.org'])->assertSessionHasErrors('label');
    $this->get(route('goodform.audience.index', ['channel' => $foreign->id]))->assertNotFound();
    $this->post(route('goodform.audience.refresh', $foreign))->assertNotFound();
    $this->post(route('goodform.audience.references.store', $foreign), ['kind' => 'account', 'label' => 'test'])->assertNotFound();
    $evidence = BuildInstagramAudience::brainEvidence($workspace, $channel);
    expect($evidence['references'])->toHaveCount(2)
        ->and(collect($evidence['references'])->firstWhere('kind', 'account')['label'])->toBe('campus.club')
        ->and(collect($evidence['references'])->firstWhere('kind', 'account')['note'])->toBe('Short lab tours.')
        ->and(BuildInstagramAudience::brainEvidence($workspace, $localSecond)['references'])->toBe([])
        ->and(BuildInstagramAudience::brainEvidence($otherWorkspace, $channel)['references'])->toBe([]);
    $entry = BuildInstagramAudience::references($workspace, $channel)->firstOrFail();
    $this->delete(route('goodform.audience.references.destroy', [$localSecond, $entry]))->assertNotFound();
    $this->delete(route('goodform.audience.references.destroy', [$channel, $entry]))->assertRedirect();
    $channel->update(['status' => Status::Disconnected]);
    expect(BuildInstagramAudience::brainEvidence($workspace, $channel)['references'])->toBe([]);
});
