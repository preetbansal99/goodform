<?php

declare(strict_types=1);

use App\Actions\Goodform\GoodformBrain;
use App\Actions\Goodform\WorkspaceTrendMatches;
use App\Actions\Post\Approval\ApprovePost;
use App\Actions\Post\Approval\RequestHumanReview;
use App\Ai\Agents\GoodformStrategist;
use App\Enums\BrainRunStatus;
use App\Enums\Post\Status as PostStatus;
use App\Enums\PostPlatform\ContentType;
use App\Enums\SocialAccount\Platform;
use App\Jobs\Agent\GenerateBrainDirections;
use App\Jobs\PublishPost;
use App\Models\AnalyticsPublication;
use App\Models\GoodformBrainRun;
use App\Models\GoodformChatGptConnection;
use App\Models\Post;
use App\Models\SocialAccount;
use App\Models\User;
use App\Models\Workspace;
use App\Services\ChatGptPlan;
use App\Support\PostApproval;
use Firebase\JWT\JWT;
use Illuminate\Http\Client\Request;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Str;
use Inertia\Testing\AssertableInertia as Assert;

/** @return array{User, Workspace, SocialAccount} */
function brainStudioWorkspace(): array
{
    $owner = User::factory()->create();
    $workspace = Workspace::factory()->for($owner, 'owner')->create(['account_id' => $owner->account_id]);
    $workspace->members()->attach($owner->id, membershipPivot('admin'));
    $owner->update(['current_workspace_id' => $workspace->id]);

    return [$owner, $workspace, SocialAccount::factory()->for($workspace)->x()->create()];
}

/** @return array<string, mixed> */
function brainStudioBrief(array $overrides = []): array
{
    return [
        'format' => 'tweet',
        'niche' => 'Woodworking',
        'goal' => 'Teach one practical technique',
        'voice' => 'Plain and specific',
        'brief' => 'Introduce a way to remove a small dent using tools I own.',
        'include_trends' => false,
        ...$overrides,
    ];
}

/** @return array<string, mixed> */
function brainStudioDirections(array $evidence = []): array
{
    return [
        'candidates' => array_map(fn (string $id): array => [
            'id' => $id,
            'title' => "Direction {$id}",
            'hook' => "Opening promise {$id}",
            'audience_value' => 'A practical repair technique.',
            'outline' => ['Show the setup', 'Show the result'],
            'publishable_text' => 'Show the repair, then explain it.',
            'evidence_ids' => $evidence,
            'hypothesis' => 'Showing the result earlier helps viewers understand what they are about to learn.',
            'why_this_creator' => 'It fits the audience’s interest in short repairs.',
            'production_plan' => 'Film one overhead shot.',
            'experiment' => [
                'change' => 'Show the result first',
                'primary_metric' => 'views',
                'window_hours' => 48,
                'comparison' => 'Compare with the median of three similar posts.',
                'confounders' => ['Publishing time'],
            ],
            'limitations' => ['A single post cannot establish cause.'],
        ], ['A', 'B', 'C']),
        'selected_id' => 'B',
        'selection_reason' => 'The production is easy to repeat.',
        'missing_data' => ['No retention data.'],
    ];
}

beforeEach(function (): void {
    config([
        'goodform_brain.provider' => 'openai',
        'goodform_brain.model' => 'brain-test-model',
        'ai.providers.openai.key' => 'fake-brain-key',
    ]);
});

test('ChatGPT starts only on loopback and completes one OAuth callback without sharing the app session', function () {
    [$owner, $workspace] = brainStudioWorkspace();
    $start = route('goodform.brain.chatgpt.connect', absolute: false);
    $this->actingAs($owner)->post($start)->assertNotFound();

    config(['app.url' => 'http://127.0.0.1:8946', 'ai.providers.openai.key' => null]);
    $storage = sys_get_temp_dir().'/goodform-chatgpt-test-'.Str::uuid();
    $this->app->useStoragePath($storage);
    try {
        $this->post('http://localhost:8946'.$start)->assertNotFound();
        $response = $this->postJson('http://127.0.0.1:8946'.$start)->assertOk()
            ->assertHeaderContains('Cache-Control', 'no-store');
        $location = $response->json('authorization_url');
        expect($location)->toStartWith(ChatGptPlan::ISSUER.'/api/accounts/authorize?');
        parse_str(parse_url($location, PHP_URL_QUERY), $oauth);
        expect($oauth['client_id'])->toBe('dynamic_agent_client')
            ->and($oauth['ext_agent_host_id'])->toStartWith('urn:uuid:')
            ->and($oauth['code_challenge_method'])->toBe('S256')
            ->and($oauth['scope'])->toContain('chatgpt.tokens.use.direct');

        $private = openssl_pkey_new(['private_key_bits' => 2048]);
        $key = openssl_pkey_get_details($private)['rsa'];
        $client = 'oaiapp_goodform-test';
        $idToken = JWT::encode([
            'iss' => ChatGptPlan::ISSUER, 'aud' => $client, 'sub' => 'chatgpt-user-test',
            'nonce' => $oauth['nonce'], 'email' => 'brain@example.test', 'iat' => now()->timestamp,
            'exp' => now()->addHour()->timestamp,
        ], $private, 'RS256', 'test-key');
        Http::fake([
            ChatGptPlan::ISSUER.'/api/accounts/oauth/token' => Http::response([
                'id_token' => $idToken, 'access_token' => 'fake-openai-access', 'refresh_token' => 'fake-openai-refresh',
                'expires_in' => 3600, 'scope' => 'openid offline_access resource.invoke chatgpt.tokens.use.direct',
            ]),
            ChatGptPlan::ISSUER.'/.well-known/jwks.json' => Http::response(['keys' => [[
                'kid' => 'test-key', 'kty' => 'RSA', 'alg' => 'RS256',
                'n' => JWT::urlsafeB64Encode($key['n']), 'e' => JWT::urlsafeB64Encode($key['e']),
            ]]]),
            ChatGptPlan::RESOURCE.'/models' => Http::response(['models' => [
                ['visibility' => 'hidden', 'slug' => 'hidden-model'],
                ['visibility' => 'list', 'slug' => 'brain-test-model'],
            ]]),
        ]);

        $this->app['auth']->forgetGuards();
        $callback = $oauth['redirect_uri'].'?'.http_build_query(['state' => $oauth['state'], 'code' => 'fake-code', 'client_id' => $client]);
        $return = $oauth['redirect_uri'];
        $this->get($callback)->assertStatus(303)->assertRedirect($return)
            ->assertHeader('Referrer-Policy', 'no-referrer');
        $this->get($return)->assertOk()->assertSee('ChatGPT plan connected')->assertSee('goodform://return/chatgpt')
            ->assertDontSee('href="/workspace/brain"', escape: false)->assertDontSee('fake-openai-access');
        $this->get($callback)->assertStatus(303)->assertRedirect($return);
        $this->get($return)->assertOk()->assertSee('could not be completed');
        Http::assertSentCount(3);
        Http::assertSent(fn (Request $request): bool => ($request['client_id'] ?? null) === $client
            && $request['redirect_uri'] === $oauth['redirect_uri']
            && hash_equals($oauth['code_challenge'], JWT::urlsafeB64Encode(hash('sha256', $request['code_verifier'], true))));

        $connection = GoodformChatGptConnection::query()->sole();
        expect($connection->workspace_id)->toBe($workspace->id)
            ->and($connection->getRawOriginal('registration'))->not->toContain('fake-openai-access');
        $brain = 'http://127.0.0.1:8946'.route('goodform.brain.index', absolute: false);
        $this->actingAs($owner)->get($brain)->assertInertia(fn (Assert $page) => $page
            ->where('provider.configured', true)->where('chatgpt.email', 'brain@example.test')
            ->missing('chatgpt.registration')->etc());
        [$other] = brainStudioWorkspace();
        $this->actingAs($other)->get($brain)->assertInertia(fn (Assert $page) => $page
            ->where('provider.configured', false)->where('chatgpt.email', null)->etc());
    } finally {
        File::deleteDirectory($storage);
    }
});

test('ChatGPT plan refreshes expired credentials and generates only a consented brief', function () {
    config(['app.url' => 'http://127.0.0.1:8946', 'ai.providers.openai.key' => null]);
    [$owner, $workspace] = brainStudioWorkspace();
    $connection = GoodformChatGptConnection::query()->create([
        'workspace_id' => $workspace->id,
        'user_id' => $owner->id,
        'registration' => [
            'client_id' => 'oaiapp_test', 'subject' => 'test', 'email' => 'brain@example.test',
            'model' => 'brain-test-model', 'expires_at' => now()->subMinute()->timestamp,
            'scopes' => ['chatgpt.tokens.use.direct'], 'access_token' => 'old-access', 'refresh_token' => 'old-refresh',
        ],
    ]);
    $events = 'data: '.json_encode(['type' => 'response.output_text.delta', 'delta' => json_encode(brainStudioDirections(), JSON_THROW_ON_ERROR)], JSON_THROW_ON_ERROR)
        ."\n\ndata: {\"type\":\"response.completed\"}\n\n";
    Http::fake([
        ChatGptPlan::ISSUER.'/api/accounts/oauth/token' => Http::response([
            'access_token' => 'new-access', 'refresh_token' => 'new-refresh', 'expires_in' => 3600,
        ]),
        ChatGptPlan::RESOURCE.'/responses' => Http::response($events, 200, ['Content-Type' => 'text/event-stream']),
    ]);

    $this->actingAs($owner)->post(route('goodform.brain.prepare'), brainStudioBrief())->assertSessionHasNoErrors();
    $run = GoodformBrainRun::query()->sole();
    $generate = route('goodform.brain.generate', $run);
    $this->post($generate, ['brief_hash' => $run->brief_hash])->assertSessionHasErrors('consent');
    Http::assertNothingSent();
    $accepted = ['brief_hash' => $run->brief_hash, 'consent' => true];
    $this->post($generate, $accepted)->assertSessionHasNoErrors();
    $this->post($generate, $accepted)->assertSessionHasNoErrors();

    expect($run->fresh()->status)->toBe(BrainRunStatus::Complete)
        ->and($run->fresh()->result['selected_id'])->toBe('B')
        ->and($connection->fresh()->registration['refresh_token'])->toBe('new-refresh');
    Http::assertSentCount(2);
    Http::assertSent(fn (Request $request): bool => $request->url() === ChatGptPlan::RESOURCE.'/responses'
        && $request->hasHeader('Authorization', 'Bearer new-access')
        && $request['store'] === false && $request['stream'] === true
        && $request['input'][0]['content'] === $run->brief
        && $request['text']['format']['strict'] === true);
    $this->assertDatabaseCount('posts', 0);
});

test('preparation freezes an author’s selected channel evidence and can run without hosted credentials', function () {
    [$owner, $workspace, $channel] = brainStudioWorkspace();
    [, , $otherChannel] = brainStudioWorkspace();
    $visible = AnalyticsPublication::factory()->for($workspace)->for($channel)->create(['excerpt' => 'Selected channel evidence']);
    AnalyticsPublication::factory()->for($otherChannel->workspace)->for($otherChannel)->create(['excerpt' => 'Another workspace evidence']);
    config(['ai.providers.openai.key' => null]);
    GoodformStrategist::fake()->preventStrayPrompts();

    $this->actingAs($owner)->post(route('goodform.brain.prepare'), brainStudioBrief([
        'channel_id' => $channel->id,
    ]))->assertSessionHasNoErrors();
    $run = GoodformBrainRun::query()->sole();
    $history = route('goodform.brain.index', ['run' => $run->id]);

    $this->get($history)->assertInertia(fn (Assert $page) => $page
        ->component('goodform/Brain')
        ->where('run.brief.evidence.0.id', 'post:'.$visible->id)
        ->has('run.brief.evidence', 1)
        ->where('run.can_generate', false)
        ->missing('provider.key'));

    $this->post(route('goodform.brain.generate', $run), [
        'consent' => true,
        'brief_hash' => $run->brief_hash,
    ])->assertSessionHasErrors('run');

    expect($run->fresh()->status)->toBe(BrainRunStatus::Prepared)
        ->and($run->fresh()->consented_at)->toBeNull();
    GoodformStrategist::assertNeverPrompted();
});

test('only the author in the active workspace can open a prepared brief or call its generation endpoint', function () {
    [$owner, $workspace, $channel] = brainStudioWorkspace();
    $colleague = workspaceMember($workspace, 'admin');
    GoodformStrategist::fake()->preventStrayPrompts();

    $this->actingAs($owner)->post(route('goodform.brain.prepare'), brainStudioBrief())->assertSessionHasNoErrors();
    $run = GoodformBrainRun::query()->sole();
    $this->actingAs($colleague)->get(route('goodform.brain.index', ['run' => $run->id]))->assertNotFound();
    $this->post(route('goodform.brain.generate', $run), [
        'consent' => true,
        'brief_hash' => $run->brief_hash,
    ])->assertNotFound();

    $other = Workspace::factory()->for($owner, 'owner')->create(['account_id' => $owner->account_id]);
    $other->members()->attach($owner->id, membershipPivot('admin'));
    $owner->update(['current_workspace_id' => $other->id]);
    $this->actingAs($owner->fresh())->get(route('goodform.brain.index', ['run' => $run->id]))->assertNotFound();
    $this->post(route('goodform.brain.prepare'), brainStudioBrief(['channel_id' => $channel->id]))->assertSessionHasErrors('channel_id');
    GoodformStrategist::assertNeverPrompted();
});

test('generation sends reviewed context on explicit consent and a replay creates no additional provider call', function () {
    [$owner, $workspace] = brainStudioWorkspace();
    $markdown = "# Brand profile\nVoice: warm and specific.\nAudience: débutants.\n";
    GoodformStrategist::fake([brainStudioDirections()])->preventStrayPrompts();
    $this->actingAs($owner)->post(route('goodform.brain.brand-profile.store'), [
        'brand_file' => UploadedFile::fake()->createWithContent('brand.md', $markdown),
    ])->assertSessionHasNoErrors();
    $savedWorkspace = $workspace->fresh();
    expect($savedWorkspace->goodform_brand_profile)->toBe($markdown)
        ->and($savedWorkspace->getRawOriginal('goodform_brand_profile'))->not->toContain($markdown)
        ->and($savedWorkspace->toArray())->not->toHaveKey('goodform_brand_profile');
    $this->get(route('goodform.brain.index'))->assertInertia(fn (Assert $page) => $page
        ->where('brandProfile.configured', true)
        ->where('brandProfile.can_manage', true)
        ->missing('brandProfile.markdown'));

    $this->post(route('goodform.brain.prepare'), brainStudioBrief())->assertSessionHasNoErrors();
    $run = GoodformBrainRun::query()->sole();
    $this->get(route('goodform.brain.index', ['run' => $run->id]))
        ->assertInertia(fn (Assert $page) => $page->where('run.brief.brand_profile', $markdown));
    $generate = route('goodform.brain.generate', $run);

    $this->post($generate, ['brief_hash' => $run->brief_hash])->assertSessionHasErrors('consent');
    $this->post($generate, ['consent' => true, 'brief_hash' => str_repeat('a', 64)])->assertSessionHasErrors('run');
    GoodformStrategist::assertNeverPrompted();

    $this->post($generate, ['consent' => true, 'brief_hash' => $run->brief_hash])->assertSessionHasNoErrors();
    $this->post($generate, ['consent' => true, 'brief_hash' => $run->brief_hash])->assertSessionHasNoErrors();

    GoodformStrategist::assertPrompted($run->brief);
    expect($run->fresh()->status)->toBe(BrainRunStatus::Complete)
        ->and($run->fresh()->result['selected_id'])->toBe('B')
        ->and($run->fresh()->consented_at)->not->toBeNull();
    $this->assertDatabaseCount('posts', 0);
});

test('only workspace admins manage the brand profile and members choose when to use it', function () {
    [, $workspace] = brainStudioWorkspace();
    [$ownerElsewhere, $otherWorkspace] = brainStudioWorkspace();
    $admin = workspaceMember($workspace, 'admin');
    $member = workspaceMember($workspace);
    $store = route('goodform.brain.brand-profile.store');
    $remove = route('goodform.brain.brand-profile.destroy');
    $prepare = route('goodform.brain.prepare');
    $markdown = "# Brand\nVoice: direct.\n";
    GoodformStrategist::fake()->preventStrayPrompts();

    $this->actingAs($admin)->post($store, [
        'brand_file' => UploadedFile::fake()->createWithContent('brand.md', $markdown),
    ])->assertSessionHasNoErrors();
    $this->actingAs($member)->post($store, [
        'brand_file' => UploadedFile::fake()->createWithContent('brand.md', 'Overwrite'),
    ])->assertForbidden();
    $this->delete($remove)->assertForbidden();
    $this->post($prepare, brainStudioBrief(['include_brand_profile' => false]))->assertSessionHasNoErrors();
    expect(GoodformBrainRun::query()->sole()->context())->not->toHaveKey('brand_profile');

    $this->actingAs($ownerElsewhere)->post($prepare, brainStudioBrief())->assertSessionHasNoErrors();
    expect(GoodformBrainRun::query()->where('workspace_id', $otherWorkspace->id)->sole()->context())
        ->not->toHaveKey('brand_profile');
    expect($workspace->fresh()->goodform_brand_profile)->toBe($markdown);
    GoodformStrategist::assertNeverPrompted();
});

test('invalid brand files leave the saved profile unchanged', function (string $name, string $markdown) {
    [$owner, $workspace] = brainStudioWorkspace();
    $workspace->forceFill(['goodform_brand_profile' => 'Existing profile'])->save();

    $this->actingAs($owner)->post(route('goodform.brain.brand-profile.store'), [
        'brand_file' => UploadedFile::fake()->createWithContent($name, $markdown),
    ])->assertSessionHasErrors('brand_file');
    expect($workspace->fresh()->goodform_brand_profile)->toBe('Existing profile');
})->with([
    'wrong extension' => ['brand.txt', '# Brand'],
    'empty' => ['brand.md', " \t\n"],
    'binary' => ['brand.md', "PNG\0file"],
    'invalid UTF-8' => ['brand.md', "\xFF"],
    'over size limit' => ['brand.md', str_repeat('a', 24 * 1024 + 1)],
]);

test('changing a brand profile requires a fresh brief before generation', function (bool $remove) {
    [$owner, $workspace] = brainStudioWorkspace();
    $workspace->forceFill(['goodform_brand_profile' => 'Old brand profile'])->save();
    GoodformStrategist::fake()->preventStrayPrompts();
    $this->actingAs($owner)->post(route('goodform.brain.prepare'), brainStudioBrief())->assertSessionHasNoErrors();
    $run = GoodformBrainRun::query()->sole();
    $replacement = 'Updated brand profile';

    if ($remove) {
        $this->delete(route('goodform.brain.brand-profile.destroy'))->assertSessionHasNoErrors();
    } else {
        $this->post(route('goodform.brain.brand-profile.store'), [
            'brand_file' => UploadedFile::fake()->createWithContent('brand.md', $replacement),
        ])->assertSessionHasNoErrors();
    }

    expect($workspace->fresh()->goodform_brand_profile)->toBe($remove ? null : $replacement);
    $this->get(route('goodform.brain.index', ['run' => $run->id]))
        ->assertInertia(fn (Assert $page) => $page->where('run.brand_profile_outdated', true)->where('run.can_generate', false));
    $this->post(route('goodform.brain.generate', $run), [
        'consent' => true,
        'brief_hash' => $run->brief_hash,
    ])->assertSessionHasErrors('run');
    GoodformStrategist::assertNeverPrompted();
})->with(['removed' => [true], 'replaced' => [false]]);

test('unknown evidence references fail the run and cannot create a draft', function () {
    [$owner, , $channel] = brainStudioWorkspace();
    GoodformStrategist::fake([brainStudioDirections(['post:invented'])])->preventStrayPrompts();
    $this->actingAs($owner)->post(route('goodform.brain.prepare'), brainStudioBrief())->assertSessionHasNoErrors();
    $run = GoodformBrainRun::query()->sole();
    $generate = route('goodform.brain.generate', $run);

    $this->post($generate, ['consent' => true, 'brief_hash' => $run->brief_hash])->assertSessionHasErrors('run');
    $this->post($generate, ['consent' => true, 'brief_hash' => $run->brief_hash])->assertSessionHasErrors('run');
    $this->post(route('goodform.brain.draft', $run), ['candidate_id' => 'A', 'channel_id' => $channel->id])->assertSessionHasErrors('run');

    expect($run->fresh()->status)->toBe(BrainRunStatus::Failed)
        ->and($run->fresh()->result)->toBeNull();
    $this->assertDatabaseCount('posts', 0);
});

test('selecting a direction creates one ordinary unapproved draft in the connected destination', function () {
    [$owner, $workspace, $channel] = brainStudioWorkspace();
    [, , $otherChannel] = brainStudioWorkspace();
    Queue::fake([PublishPost::class]);
    GoodformStrategist::fake([brainStudioDirections()])->preventStrayPrompts();
    $this->actingAs($owner)->post(route('goodform.brain.prepare'), brainStudioBrief())->assertSessionHasNoErrors();
    $run = GoodformBrainRun::query()->sole();
    $this->post(route('goodform.brain.generate', $run), ['consent' => true, 'brief_hash' => $run->brief_hash])->assertSessionHasNoErrors();
    $draft = route('goodform.brain.draft', $run);

    $this->post($draft, ['candidate_id' => 'A', 'channel_id' => $otherChannel->id])->assertSessionHasErrors('channel_id');
    $input = ['candidate_id' => 'A', 'channel_id' => $channel->id, 'status' => 'publishing'];
    $this->post($draft, $input)->assertSessionHasNoErrors();
    $post = Post::query()->sole();
    $this->post($draft, $input)->assertRedirect(route('app.posts.edit', $post))->assertSessionHasNoErrors();

    expect($post->status)->toBe(PostStatus::Draft)
        ->and($post->approved_revision)->toBeNull()
        ->and($post->scheduled_at)->toBeNull()
        ->and($post->workspace_id)->toBe($workspace->id)
        ->and($post->social_account_id)->toBe($channel->id)
        ->and($post->content)->toBe('Show the repair, then explain it.');
    $this->assertDatabaseCount('posts', 1);
    Queue::assertNotPushed(PublishPost::class);
});

test('the handoff preserves an older selected source, rejects other channels and includes only an explicitly selected image', function () {
    [$owner, $workspace, $channel] = brainStudioWorkspace();
    $channel->update(['platform' => Platform::Instagram]);
    $image = 'https://scontent.example.cdninstagram.com/media/frame.jpg?token=temporary-fixture';
    $selected = AnalyticsPublication::factory()->for($workspace)->for($channel)->create([
        'content_type' => 'story', 'provider_published_at' => now()->subDays(20), 'preview_metadata' => ['thumbnail_url' => $image],
    ]);
    AnalyticsPublication::factory()->for($workspace)->for($channel)->count(9)->create(['content_type' => 'story']);
    [, $foreignWorkspace, $foreignChannel] = brainStudioWorkspace();
    $foreign = AnalyticsPublication::factory()->for($foreignWorkspace)->for($foreignChannel)->create();
    $entry = route('goodform.brain.index', ['intent' => 'experiment', 'channel_id' => $channel->id, 'source_id' => $selected->id]);
    $this->actingAs($owner)->get($entry)->assertInertia(fn (Assert $page) => $page->where('selection.source.id', $selected->id)
        ->where('selection.source.has_image', true)->where('selection.source.format', 'story')->where('selection.experiment', true));
    $this->get(route('goodform.brain.index', ['channel_id' => $channel->id, 'source_id' => $foreign->id]))->assertNotFound();
    $url = route('goodform.brain.prepare');
    $brief = brainStudioBrief(['channel_id' => $channel->id, 'source_id' => $selected->id, 'format' => 'story']);
    $this->post($url, [...$brief, 'source_id' => $foreign->id])->assertSessionHasErrors('source_id');
    $this->post($url, $brief)->assertSessionHasNoErrors();
    $run = GoodformBrainRun::query()->sole();
    expect($run->context()['evidence'])->toHaveCount(8)
        ->and($run->context()['evidence'][0]['id'])->toBe('post:'.$selected->id)
        ->and($run->brief)->not->toContain($image);

    config(['app.url' => 'http://127.0.0.1:8946', 'ai.providers.openai.key' => null]);
    GoodformChatGptConnection::query()->create([
        'workspace_id' => $workspace->id, 'user_id' => $owner->id,
        'registration' => ['client_id' => 'test-client', 'model' => 'test-model', 'expires_at' => now()->addHour()->timestamp,
            'scopes' => ['chatgpt.tokens.use.direct'], 'access_token' => 'test-access'],
    ]);
    $events = 'data: '.json_encode(['type' => 'response.output_text.delta', 'delta' => json_encode(brainStudioDirections(['post:'.$selected->id]), JSON_THROW_ON_ERROR)], JSON_THROW_ON_ERROR)
        ."\n\ndata: {\"type\":\"response.completed\"}\n\n";
    Http::fake([ChatGptPlan::RESOURCE.'/responses' => Http::response($events)]);
    $this->post($url, [...$brief, 'include_visual' => true])->assertSessionHasNoErrors();
    $visualRun = GoodformBrainRun::query()->where('id', '!=', $run->id)->sole();
    $this->post(route('goodform.brain.generate', $visualRun), ['brief_hash' => $visualRun->brief_hash])->assertSessionHasErrors('consent');
    Http::assertNothingSent();
    $this->post(route('goodform.brain.generate', $visualRun), ['consent' => true, 'brief_hash' => $visualRun->brief_hash])->assertSessionHasNoErrors();
    Http::assertSent(fn (Request $request): bool => $request['input'][0]['content'][1] === ['type' => 'input_image', 'image_url' => $image, 'detail' => 'low']
        && ! str_contains($request['input'][0]['content'][0]['text'], $image));
    expect($visualRun->fresh()->status)->toBe(BrainRunStatus::Complete)
        ->and($visualRun->format->draftType($channel->platform))->toBe(ContentType::InstagramStory);
    $selected->update(['preview_metadata' => ['thumbnail_url' => 'https://unrelated.example/asset.jpg']]);
    $this->post($url, [...$brief, 'include_visual' => true])->assertSessionHasErrors('include_visual');
});

test('pasted brand Markdown is stored within the same byte limit as uploads', function () {
    [$owner, $workspace] = brainStudioWorkspace();
    $url = route('goodform.brain.brand-profile.store');
    $this->actingAs($owner)->post($url, ['brand_markdown' => "# Brand\nUse campus examples."])->assertSessionHasNoErrors();
    $this->post($url, ['brand_markdown' => str_repeat('é', 13000)])->assertSessionHasErrors('brand_markdown');
    expect($workspace->fresh()->goodform_brand_profile)->toBe("# Brand\nUse campus examples.");
});

test('configured hosted provider overrides ChatGPT plan on loopback while chatgpt-plan forces fallback', function (string $provider, ?string $model, array $providerConfig) {
    [$owner] = brainStudioWorkspace();
    config([
        'app.url' => 'http://127.0.0.1:8946',
        'goodform_brain.chatgpt_plan' => true,
        'goodform_brain.provider' => $provider,
        'goodform_brain.model' => $model,
        ...$providerConfig,
    ]);

    $brain = 'http://127.0.0.1:8946'.route('goodform.brain.index', absolute: false);
    $this->actingAs($owner)->get($brain)->assertInertia(fn (Assert $page) => $page
        ->where('provider.provider', $provider)
        ->where('provider.configured', true)
        ->where('provider.local', false)
        ->where('chatgpt', null)
        ->missing('provider.key')
        ->missing('provider.url')
        ->where('provider.model', fn (mixed $resolved): bool => is_string($resolved) && $resolved !== ''));
})->with([
    'openai key' => ['openai', 'brain-test-model', ['ai.providers.openai.key' => 'sk-test-key']],
    'gemini key with default model' => ['gemini', null, ['ai.providers.gemini.key' => 'gemini-test-key', 'ai.providers.gemini.models.text.default' => null]],
]);

test('explicit chatgpt-plan provider selects ChatGPT plan even when a hosted key exists', function () {
    [$owner] = brainStudioWorkspace();
    config([
        'app.url' => 'http://127.0.0.1:8946',
        'goodform_brain.chatgpt_plan' => true,
        'goodform_brain.provider' => ChatGptPlan::PROVIDER,
        'ai.providers.openai.key' => 'sk-test-key',
    ]);

    $brain = 'http://127.0.0.1:8946'.route('goodform.brain.index', absolute: false);
    $this->actingAs($owner)->get($brain)->assertInertia(fn (Assert $page) => $page
        ->where('provider.provider', ChatGptPlan::PROVIDER)
        ->where('provider.configured', false)
        ->where('provider.local', false)
        ->where('chatgpt.connected', false));
});

test('local ollama loopback endpoint is configured without an API key and overrides ChatGPT plan', function (string $url) {
    [$owner] = brainStudioWorkspace();
    config([
        'app.url' => 'http://127.0.0.1:8946',
        'goodform_brain.chatgpt_plan' => true,
        'goodform_brain.provider' => 'ollama',
        'goodform_brain.model' => null,
        'ai.providers.ollama.url' => $url,
        'ai.providers.ollama.key' => '',
    ]);

    $brain = 'http://127.0.0.1:8946'.route('goodform.brain.index', absolute: false);
    $this->actingAs($owner)->get($brain)->assertInertia(fn (Assert $page) => $page
        ->where('provider.provider', 'ollama')
        ->where('provider.model', 'qwen3:8b')
        ->where('provider.configured', true)
        ->where('provider.local', true)
        ->where('chatgpt', null)
        ->missing('provider.key')
        ->missing('provider.url'));
})->with([
    '127.0.0.1' => ['http://127.0.0.1:11434/v1'],
    'localhost' => ['http://localhost:11434/v1'],
]);

test('insecure or unauthenticated openai-compatible and non-compatible endpoints are rejected', function (string $provider, array $settings) {
    [$owner] = brainStudioWorkspace();
    config([
        'goodform_brain.chatgpt_plan' => false,
        'goodform_brain.provider' => $provider,
        'goodform_brain.model' => 'qwen3:8b',
        "ai.providers.{$provider}" => $settings,
    ]);

    $this->actingAs($owner)->get(route('goodform.brain.index'))->assertInertia(fn (Assert $page) => $page
        ->where('provider.provider', $provider)
        ->where('provider.configured', false)
        ->missing('provider.key')
        ->missing('provider.url'));
})->with([
    'non-loopback http' => ['ollama', ['driver' => 'openai-compatible', 'url' => 'http://example.com/v1', 'key' => 'secret']],
    'spoofed loopback suffix' => ['ollama', ['driver' => 'openai-compatible', 'url' => 'http://127.0.0.1.evil.com/v1', 'key' => 'secret']],
    'userinfo bypass' => ['ollama', ['driver' => 'openai-compatible', 'url' => 'http://127.0.0.1@evil.com/v1', 'key' => 'secret']],
    'loopback http on non-compatible driver' => ['openai', ['driver' => 'openai', 'url' => 'http://127.0.0.1:11434/v1', 'key' => 'secret']],
    'remote https openai-compatible without key' => ['ollama', ['driver' => 'openai-compatible', 'url' => 'https://vllm.example.com/v1', 'key' => '']],
]);

test('the daily workflow queues generation once and keeps the outline and hypothesis with the approved revision', function () {
    [$owner, $workspace, $channel] = brainStudioWorkspace();
    Queue::fake();
    GoodformStrategist::fake([brainStudioDirections()])->preventStrayPrompts();
    $this->actingAs($owner);
    $run = GoodformBrain::prepare($workspace, $owner, brainStudioBrief(['channel_id' => $channel->id]), []);
    GoodformBrain::generate($workspace, $run, $run->brief_hash, true);
    Queue::assertPushed(GenerateBrainDirections::class, 1);
    $job = new GenerateBrainDirections($run->id);
    $job->handle();
    $job->handle();
    expect($run->refresh()->status)->toBe(BrainRunStatus::Complete);
    $post = GoodformBrain::createDraft($workspace, $owner, $run, 'A', $channel->id);
    $this->getJson(route('goodform.tools.outline', $post))->assertOk()->assertJsonPath('points.0', 'Show the setup');
    $this->assertDatabaseCount('goodform_experiments', 0);
    RequestHumanReview::execute($post, $owner);
    $post->refresh();
    ApprovePost::execute($post, $owner, $post->review_revision, array_fill_keys(PostApproval::CHECKS, true));
    $this->assertDatabaseHas('goodform_experiments', ['post_id' => $post->id, 'window_hours' => 48, 'retrospective' => false]);
    Queue::assertNotPushed(PublishPost::class);
});

test('session tools build slides, save benchmarks and execute or pause a scoped recipe', function () {
    [$owner, $workspace] = brainStudioWorkspace();
    [$other] = brainStudioWorkspace();
    Queue::fake();
    $this->actingAs($owner)->postJson(route('goodform.tools.carousel'), ['topic' => 'A guide', 'points' => ['One', 'Two']])
        ->assertOk()->assertJsonCount(4, 'data.slides');
    $this->postJson(route('goodform.tools.competitor'), ['platform' => 'instagram', 'handle' => 'sample', 'engagement_rate' => 2.7, 'posts_per_week' => 3])->assertCreated();
    $recipe = $this->postJson(route('goodform.tools.recipe'), ['prompt' => 'Every week write a draft about our news'])
        ->assertCreated()->assertJsonPath('data.specialist', 'draft_assistant')->assertJsonPath('data.trigger_event', 'schedule_weekly')->json('data.id');
    $this->postJson(route('goodform.tools.run', $recipe))->assertOk()->assertJsonPath('data.delegation.run.input.generate_content', true);
    $this->get(route('app.goodform.recipes'))->assertOk();
    $this->patchJson(route('goodform.tools.toggle', $recipe), ['active' => false])->assertOk();
    $this->postJson(route('goodform.tools.run', $recipe))->assertConflict();
    $this->actingAs($other)->patchJson(route('goodform.tools.toggle', $recipe), ['active' => true])->assertNotFound();
    $this->assertDatabaseCount('posts', 0);
});

test('daily recipes do not repeat early and trend matching is scoped to the workspace', function () {
    [$owner, $workspace] = brainStudioWorkspace();
    [, $other] = brainStudioWorkspace();
    Queue::fake();
    $this->actingAs($owner)->postJson(route('goodform.tools.competitor'), [
        'platform' => 'instagram', 'handle' => 'local_studio', 'posts_per_week' => 4, 'engagement_rate' => 2.2,
    ])->assertCreated();
    $items = [['title' => 'News from @LOCAL_STUDIO today'], ['title' => 'unrelated_local_studio']];
    expect(WorkspaceTrendMatches::find($workspace, $items))->toBe([$items[0]])
        ->and(WorkspaceTrendMatches::find($other, $items))->toBe([]);
    $this->postJson(route('goodform.tools.recipe'), ['frequency' => 'schedule_daily', 'prompt' => 'Review our recent audience metrics'])
        ->assertCreated()->assertJsonPath('data.specialist', 'audience_analyst');
    $this->artisan('goodform:run-recipes', ['--event' => 'schedule_daily'])->assertSuccessful();
    $this->artisan('goodform:run-recipes', ['--event' => 'schedule_daily'])->assertSuccessful();
    $this->assertDatabaseCount('agent_runs', 1);
    $this->travel(25)->hours();
    $this->artisan('goodform:run-recipes', ['--event' => 'schedule_daily'])->assertSuccessful();
    $this->assertDatabaseCount('agent_runs', 2);
    $this->assertDatabaseCount('posts', 0);
});
