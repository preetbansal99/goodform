<?php

declare(strict_types=1);

use App\Ai\Agents\IdeaGenerator;
use App\Enums\User\Locale;
use App\Models\AnalyticsPublication;
use App\Models\GoodformChatGptConnection;
use App\Models\Idea;
use App\Models\SocialAccount;
use App\Models\User;
use App\Models\Workspace;
use App\Services\ChatGptPlan;
use App\Support\AiPromptRules;
use Illuminate\Auth\Access\Response as AuthResponse;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Http;
use Laravel\Ai\Exceptions\ProviderOverloadedException;
use Laravel\Ai\Prompts\AgentPrompt;
use Symfony\Component\HttpFoundation\Response;

beforeEach(function () {
    config(['trypost.self_hosted' => false]);

    $this->user = User::factory()->create();
    $this->workspace = Workspace::factory()->create([
        'account_id' => $this->user->account_id,
        'user_id' => $this->user->id,
    ]);
    $this->workspace->members()->attach($this->user->id, membershipPivot('admin'));
    $this->user->update(['current_workspace_id' => $this->workspace->id]);
    $this->user = $this->user->fresh();
    subscribeAccount($this->user->account);
});

function generateIdeaPayload(array $overrides = []): array
{
    return array_merge([
        'business' => 'Handmade ceramics studio',
        'audience' => 'Home decor lovers',
    ], $overrides);
}

function generateIdeaFake(): void
{
    IdeaGenerator::fake([['title' => 'Behind the kiln', 'body' => 'Show the firing process.']]);
}

test('returns one generated idea without storing it', function () {
    generateIdeaFake();

    $this->actingAs($this->user)
        ->postJson(route('app.create.ideas.generate'), generateIdeaPayload())
        ->assertOk()
        ->assertExactJson(['title' => 'Behind the kiln', 'body' => 'Show the firing process.']);

    expect(Idea::count())->toBe(0);
});

test('the agent is prompted exactly once per request', function () {
    generateIdeaFake();

    $this->actingAs($this->user)->postJson(route('app.create.ideas.generate'), generateIdeaPayload())->assertOk();

    $prompted = 0;
    IdeaGenerator::assertPrompted(function (AgentPrompt $prompt) use (&$prompted): bool {
        $prompted++;

        return true;
    });
    expect($prompted)->toBe(1);
});

test('a denied AI gate returns 402 and never calls the model', function () {
    IdeaGenerator::fake();
    Gate::before(fn (User $user, string $ability): ?AuthResponse => $ability === 'useAi'
        ? AuthResponse::deny(__('billing.flash.subscription_required'))
        : null);

    $this->actingAs($this->user)->postJson(route('app.create.ideas.generate'), generateIdeaPayload())
        ->assertStatus(Response::HTTP_PAYMENT_REQUIRED)
        ->assertJsonPath('message', __('billing.flash.subscription_required'));

    expect(Idea::count())->toBe(0);
    IdeaGenerator::assertNeverPrompted();
});

test('the audience and the business are required', function (string $field) {
    IdeaGenerator::fake();

    $this->actingAs($this->user)->postJson(route('app.create.ideas.generate'), generateIdeaPayload([$field => null]))
        ->assertUnprocessable()->assertJsonValidationErrors([$field]);

    IdeaGenerator::assertNeverPrompted();
})->with(['business', 'audience']);

test('notes are optional and bounded', function () {
    generateIdeaFake();

    $this->actingAs($this->user)->postJson(route('app.create.ideas.generate'), generateIdeaPayload(['notes' => str_repeat('a', AiPromptRules::PROMPT_MAX_LENGTH + 1)]))
        ->assertUnprocessable()->assertJsonValidationErrors(['notes']);
    IdeaGenerator::assertNeverPrompted();

    $this->actingAs($this->user)->postJson(route('app.create.ideas.generate'), generateIdeaPayload())->assertOk();
    $this->actingAs($this->user)->postJson(route('app.create.ideas.generate'), generateIdeaPayload(['notes' => 'Launch next week']))->assertOk();

    IdeaGenerator::assertPrompted(fn (AgentPrompt $prompt): bool => $prompt->agent->notes === 'Launch next week'
        && str_contains($prompt->agent->instructions(), 'Launch next week'));
});

test('the prompt uses the requesters language and only their answers', function () {
    generateIdeaFake();
    $this->user->update(['locale' => Locale::PortugueseBrazil]);

    $this->actingAs($this->user->fresh())->postJson(route('app.create.ideas.generate'), generateIdeaPayload())->assertOk();

    IdeaGenerator::assertPrompted(fn (AgentPrompt $prompt): bool => $prompt->agent->locale === Locale::PortugueseBrazil
        && str_contains($prompt->agent->instructions(), 'Brazilian Portuguese (pt-BR)')
        && str_contains($prompt->agent->instructions(), 'Handmade ceramics studio')
        && str_contains($prompt->agent->instructions(), 'Home decor lovers'));

    $parameters = collect((new ReflectionClass(IdeaGenerator::class))->getConstructor()->getParameters())
        ->map(fn (ReflectionParameter $parameter) => (string) $parameter->getType());

    expect($parameters->contains(Workspace::class))->toBeFalse();
});

test('a user outside the workspace cannot generate ideas', function () {
    IdeaGenerator::fake();
    $outsider = workspaceOutsider($this->workspace);

    $this->actingAs($outsider->fresh())->postJson(route('app.create.ideas.generate'), generateIdeaPayload())->assertForbidden();
    IdeaGenerator::assertNeverPrompted();
});

test('user data reaches the model unescaped', function () {
    $instructions = (new IdeaGenerator(Locale::English, "Joe's R&D <lab>", 'Q&A "fans"', "Don't use &"))->instructions();

    expect($instructions)->toContain("Joe's R&D <lab>")
        ->toContain('Q&A "fans"')
        ->toContain("Don't use &");
});

test('model output is bounded', function () {
    IdeaGenerator::fake([['title' => str_repeat('x', 400), 'body' => str_repeat('y', 12000)]]);

    $response = $this->actingAs($this->user)->postJson(route('app.create.ideas.generate'), generateIdeaPayload())->assertOk();

    expect(mb_strlen($response->json('title')))->toBe(255)
        ->and(mb_strlen($response->json('body')))->toBe(AiPromptRules::PROMPT_MAX_LENGTH);
});

test('an empty title from the model fails with a message', function () {
    IdeaGenerator::fake([['title' => '   ', 'body' => 'b']]);

    $this->actingAs($this->user)->postJson(route('app.create.ideas.generate'), generateIdeaPayload())
        ->assertStatus(Response::HTTP_BAD_GATEWAY)
        ->assertJsonPath('message', __('create.ideas.errors.generate_failed'));

    expect(Idea::count())->toBe(0);
});

test('a failing provider returns a translated bad gateway', function (Throwable $failure) {
    IdeaGenerator::fake([fn () => throw $failure]);

    $this->actingAs($this->user)
        ->postJson(route('app.create.ideas.generate'), generateIdeaPayload())
        ->assertStatus(Response::HTTP_BAD_GATEWAY)
        ->assertJsonPath('message', __('create.ideas.errors.generate_failed'));
})->with([
    'overloaded' => fn () => new ProviderOverloadedException('overloaded'),
    'connection' => fn () => new ConnectionException('timeout'),
]);

test('the Mac ideas dialog uses only the signed-in user’s ChatGPT plan after consent', function () {
    config(['app.url' => 'http://127.0.0.1:8946']);
    $events = 'data: '.json_encode([
        'type' => 'response.output_text.delta',
        'delta' => '{"title":"One useful campus resource","body":"Show how a student uses the resource."}',
    ], JSON_THROW_ON_ERROR)."\n\ndata: {\"type\":\"response.completed\"}\n\n";
    Http::fake([ChatGptPlan::RESOURCE.'/responses' => Http::response($events)]);
    IdeaGenerator::fake()->preventStrayPrompts();
    $url = route('app.create.ideas.generate');
    $consented = generateIdeaPayload(['chatgpt_consent' => true]);

    $this->actingAs($this->user)->postJson($url, $consented)->assertConflict()
        ->assertJsonPath('message', __('create.ideas.errors.chatgpt_connect'));
    GoodformChatGptConnection::query()->create([
        'workspace_id' => $this->workspace->id,
        'user_id' => $this->user->id,
        'registration' => [
            'client_id' => 'oaiapp_test',
            'model' => 'idea-test-model',
            'expires_at' => now()->addHour()->timestamp,
            'scopes' => ['chatgpt.tokens.use.direct'],
            'access_token' => 'test-access',
        ],
    ]);
    $member = workspaceMember($this->workspace);
    $this->actingAs($member)->postJson($url, $consented)->assertConflict();
    $this->actingAs($this->user)->postJson($url, generateIdeaPayload())->assertUnprocessable()
        ->assertJsonValidationErrors('chatgpt_consent');
    Http::assertNothingSent();

    $this->postJson($url, $consented)->assertOk()->assertExactJson([
        'title' => 'One useful campus resource',
        'body' => 'Show how a student uses the resource.',
    ]);

    Http::assertSentCount(1);
    Http::assertSent(fn (Request $request): bool => $request->url() === ChatGptPlan::RESOURCE.'/responses'
        && $request->hasHeader('Authorization', 'Bearer test-access')
        && $request['model'] === 'idea-test-model'
        && $request['text']['format']['name'] === 'goodform_content_idea'
        && str_contains($request['instructions'], 'Handmade ceramics studio')
        && str_contains($request['instructions'], 'Home decor lovers')
        && $request['stream'] === true && $request['store'] === false);
    IdeaGenerator::assertNeverPrompted();
    $this->assertDatabaseCount('ideas', 0);
});

test('a revoked ChatGPT refresh token is cleared and a new sign-in requests plan permission', function () {
    config(['app.url' => 'http://127.0.0.1:8946']);
    Http::fake([
        ChatGptPlan::ISSUER.'/api/accounts/oauth/token' => Http::response(['error' => 'invalid_grant'], 400),
    ]);
    $connection = GoodformChatGptConnection::query()->create([
        'workspace_id' => $this->workspace->id,
        'user_id' => $this->user->id,
        'registration' => [
            'client_id' => 'oaiapp_test',
            'subject' => 'chatgpt-test',
            'model' => 'idea-test-model',
            'expires_at' => now()->subMinute()->timestamp,
            'scopes' => ['chatgpt.tokens.use.direct'],
            'access_token' => 'expired-access',
            'refresh_token' => 'revoked-refresh',
        ],
    ]);

    $this->actingAs($this->user)->postJson(route('app.create.ideas.generate'), generateIdeaPayload([
        'chatgpt_consent' => true,
    ]))->assertConflict()->assertJsonPath('message', 'Your ChatGPT connection expired. Reconnect in Brain Studio.');
    expect($connection->fresh()->registration)->not->toHaveKeys(['access_token', 'refresh_token']);
    expect($connection->fresh()->canGenerate())->toBeFalse();
    Http::assertSentCount(1);

    $connect = 'http://127.0.0.1:8946'.route('goodform.brain.chatgpt.connect', absolute: false);
    $url = $this->postJson($connect)->assertOk()->json('authorization_url');
    parse_str(parse_url($url, PHP_URL_QUERY), $oauth);
    expect($oauth)->toHaveKeys(['state', 'code_challenge'])
        ->and($oauth['client_id'])->toBe('oaiapp_test')
        ->and($oauth['prompt'])->toBe('consent')
        ->and($oauth['scope'])->toContain('chatgpt.tokens.use.direct');
});

test('a saved brand brief and one connected channel ground a consented idea and identify the posts behind it', function () {
    $this->workspace->forceFill(['goodform_brand_profile' => '# Local campus brand voice'])->save();
    $channel = SocialAccount::factory()->for($this->workspace)->x()->create();
    $post = AnalyticsPublication::factory()->for($channel)->for($this->workspace)->create(['excerpt' => 'Measured campus carousel']);
    $other = SocialAccount::factory()->create();
    AnalyticsPublication::factory()->for($other)->for($other->workspace)->create(['excerpt' => 'Private other workspace post']);
    $input = ['channel_id' => $channel->id, 'include_brand_profile' => true];
    $url = route('app.create.ideas.generate');
    IdeaGenerator::fake([
        ['title' => 'Resource series', 'body' => 'Try the first slide as a question.', 'evidence_ids' => ['post:'.$post->id]],
        ['title' => 'Invented', 'body' => 'Unknown source.', 'evidence_ids' => ['post:unrelated']],
    ])->preventStrayPrompts();
    $this->actingAs($this->user)->postJson($url, $input)->assertUnprocessable()->assertJsonValidationErrors('workspace_consent');
    $this->postJson($url, [...$input, 'workspace_consent' => true, 'channel_id' => $other->id])->assertUnprocessable()->assertJsonValidationErrors('channel_id');
    IdeaGenerator::assertNeverPrompted();

    $this->postJson($url, [...$input, 'workspace_consent' => true])->assertOk()->assertJsonPath('sources.0.id', 'post:'.$post->id);
    IdeaGenerator::assertPrompted(fn (AgentPrompt $prompt): bool => str_contains($prompt->prompt, 'Local campus brand voice')
        && str_contains($prompt->prompt, 'Measured campus carousel') && ! str_contains($prompt->prompt, 'Private other workspace post'));
    $this->postJson($url, [...$input, 'workspace_consent' => true])->assertStatus(Response::HTTP_BAD_GATEWAY);
});
