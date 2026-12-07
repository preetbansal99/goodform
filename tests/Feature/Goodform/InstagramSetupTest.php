<?php

declare(strict_types=1);

use App\Enums\SocialAccount\Platform;
use App\Models\User;
use App\Models\Workspace;
use App\Services\Social\ConnectionVerifier;
use App\Services\Social\Meta\InstagramUnifiedLogin;
use App\Socialite\InstagramProvider;
use App\Support\GoodformMacPilot;
use Illuminate\Support\Facades\Http;
use Inertia\Testing\AssertableInertia as Assert;
use Laravel\Socialite\Facades\Socialite;

beforeEach(function (): void {
    config([
        'goodform_pilot.enabled' => true,
        'trypost.self_hosted' => true,
        'app.url' => 'http://127.0.0.1:8946',
        'services.instagram.client_id' => null,
        'services.instagram.client_secret' => null,
    ]);
    $this->owner = User::factory()->create();
    $this->owner->account()->update(['owner_id' => $this->owner->id]);
    $this->workspace = Workspace::factory()->create([
        'user_id' => $this->owner->id,
        'account_id' => $this->owner->account_id,
    ]);
    $this->owner->update(['current_workspace_id' => $this->workspace->id]);
    $this->setupPath = route('goodform.instagram-setup.edit', $this->workspace, absolute: false);
    $this->setupUrl = 'http://127.0.0.1:8946'.$this->setupPath;
    $this->credentials = ['client_id' => '1234567890', 'client_secret' => 'test-instagram-secret-only'];
});

test('the workspace owner can store and replace Instagram credentials without receiving them back', function () {
    $this->actingAs($this->owner)->get($this->setupUrl)->assertOk()
        ->assertInertia(fn (Assert $page) => $page->component('goodform/InstagramSetup')->where('configured', false)->etc());

    $this->putJson($this->setupUrl, $this->credentials)->assertNoContent()->assertHeaderContains('Cache-Control', 'no-store');
    $workspace = $this->workspace->fresh();
    expect($workspace->getRawOriginal('goodform_instagram_credentials'))->not->toContain($this->credentials['client_secret'])
        ->and($workspace->goodform_instagram_credentials)->toEqual($this->credentials)
        ->and($workspace->toArray())->not->toHaveKey('goodform_instagram_credentials');

    $this->get($this->setupUrl)->assertOk()->assertHeaderContains('Cache-Control', 'no-store')
        ->assertDontSee($this->credentials['client_secret'])
        ->assertInertia(fn (Assert $page) => $page->component('goodform/InstagramSetup')->where('configured', true)
            ->missing('client_secret')->missing('client_id')->etc());

    $next = ['client_id' => '2345678901', 'client_secret' => 'test-replacement-secret'];
    $this->putJson($this->setupUrl, $next)->assertNoContent();
    expect($this->workspace->fresh()->goodform_instagram_credentials)->toEqual($next);
});

test('Instagram setup requires the active workspace owner on the local pilot', function () {
    $this->getJson($this->setupUrl)->assertUnauthorized();
    $this->putJson($this->setupUrl, $this->credentials)->assertUnauthorized();

    $admin = workspaceMember($this->workspace, 'admin');
    $this->actingAs($admin)->get($this->setupUrl)->assertForbidden();
    $this->putJson($this->setupUrl, $this->credentials)->assertForbidden();

    $this->actingAs($this->owner)->get('https://goodform.example'.$this->setupPath)->assertNotFound();
    $this->putJson('https://goodform.example'.$this->setupPath, $this->credentials)->assertNotFound();
    $this->withServerVariables(['REMOTE_ADDR' => '192.0.2.42'])->putJson($this->setupUrl, $this->credentials)->assertNotFound();
    $this->withServerVariables(['REMOTE_ADDR' => '127.0.0.1']);

    $other = Workspace::factory()->create(['account_id' => $this->owner->account_id, 'user_id' => $this->owner->id]);
    $this->owner->update(['current_workspace_id' => $other->id]);
    $this->actingAs($this->owner->fresh())->putJson($this->setupUrl, $this->credentials)->assertForbidden();

    expect($this->workspace->fresh()->goodform_instagram_credentials)->toBeNull();
});

test('updating with an invalid app ID leaves saved credentials intact and never flashes a secret', function () {
    $this->actingAs($this->owner)->putJson($this->setupUrl, $this->credentials)->assertNoContent();
    $this->from($this->setupUrl)->put($this->setupUrl, [
        'client_id' => 'incorrect',
        'client_secret' => 'a-different-test-secret',
    ])->assertRedirect($this->setupUrl)->assertSessionHasErrors('client_id')
        ->assertSessionMissing('_old_input.client_secret');
    expect($this->workspace->fresh()->goodform_instagram_credentials)->toEqual($this->credentials);
});

test('the Mac Instagram flow reads the saved credentials immediately and binds the callback to its original workspace', function () {
    $base = 'http://127.0.0.1:8946';
    $start = $base.route('app.social.instagram.connect', absolute: false);
    $callback = $base.route('app.social.instagram.callback', absolute: false);
    $finish = $base.route('app.social.connect.show', Platform::Instagram, absolute: false);

    $this->actingAs($this->owner)->get($start)->assertRedirect($finish);
    $this->get($finish)->assertInertia(fn (Assert $page) => $page
        ->where('state', 'setup_required')->where('instagramSetupUrl', $this->setupUrl.'?resume=1')->etc());
    $this->putJson($this->setupUrl, $this->credentials)->assertNoContent();

    $destination = $this->actingAs($this->owner->fresh())->get($start)->assertRedirect()->headers->get('Location');
    parse_str((string) parse_url($destination, PHP_URL_QUERY), $query);
    expect($query)->toHaveKeys(['client_id', 'redirect_uri', 'state'])
        ->and($query['client_id'])->toBe($this->credentials['client_id'])
        ->and($query['redirect_uri'])->toBe($callback)
        ->and($destination)->not->toContain($this->credentials['client_secret']);

    $other = Workspace::factory()->create(['account_id' => $this->owner->account_id, 'user_id' => $this->owner->id]);
    $other->forceFill(['goodform_instagram_credentials' => ['client_id' => '2345678901', 'client_secret' => 'other-test-secret']])->save();
    $this->owner->update(['current_workspace_id' => $other->id]);
    $this->actingAs($this->owner->fresh());

    $provider = Mockery::mock(InstagramProvider::class);
    $provider->shouldReceive('user')->once()->andThrow(new RuntimeException('Test stops before external requests'));
    Socialite::shouldReceive('buildProvider')->once()
        ->with(InstagramProvider::class, [...$this->credentials, 'redirect' => $callback])
        ->andReturn($provider);
    $this->get($callback.'?'.http_build_query(['code' => 'test-code', 'state' => $query['state']]))
        ->assertRedirect($finish);
});

test('the Mac workspace stores Unified Login credentials independently of the existing Instagram login', function () {
    $unified = ['client_id' => '4191', 'client_secret' => 'test-unified-secret', 'config_id' => '5161'];
    $this->actingAs($this->owner)->putJson($this->setupUrl, $this->credentials)->assertNoContent();
    $this->putJson($this->setupUrl.'/unified', [...$unified, 'config_id' => 'wrong'])->assertUnprocessable();
    $this->putJson($this->setupUrl.'/unified', $unified)->assertNoContent();

    $workspace = $this->workspace->fresh();
    expect($workspace->goodform_instagram_credentials)->toBe($this->credentials)
        ->and($workspace->goodform_instagram_unified_credentials)->toBe($unified)
        ->and($workspace->getRawOriginal('goodform_instagram_unified_credentials'))->not->toContain($unified['client_secret'])
        ->and($workspace->toArray())->not->toHaveKey('goodform_instagram_unified_credentials');

    $this->get($this->setupUrl)->assertOk()->assertDontSee($unified['client_secret'])
        ->assertInertia(fn (Assert $page) => $page->where('unifiedConfigured', true)
            ->where('unifiedRedirectUrl', InstagramUnifiedLogin::redirectUrl()));

    $admin = workspaceMember($workspace, 'admin');
    $this->actingAs($admin)->putJson($this->setupUrl.'/unified', $unified)->assertForbidden();
});

test('Unified Login returns through the Mac session and connects the selected Instagram account without a Page', function () {
    $credentials = ['client_id' => '4191', 'client_secret' => 'test-unified-secret', 'config_id' => '5161'];
    $this->workspace->forceFill(['goodform_instagram_unified_credentials' => $credentials])->save();
    $base = 'http://127.0.0.1:8946';
    $start = $base.route('app.social.instagram.connect', absolute: false);
    $callback = $base.route('app.social.instagram.callback', absolute: false);
    $finish = $base.route('app.social.connect.show', Platform::Instagram, absolute: false);
    $resume = $base.route('goodform.desktop.social.resume', absolute: false);
    $cookie = config('session.cookie');
    $macSession = str_repeat('a', 40);
    $browserSession = str_repeat('b', 40);
    $desktop = ['User-Agent' => 'Mozilla/5.0 GoodformMac/0.1'];
    $graph = InstagramUnifiedLogin::graphUrl();
    $token = 'test-unified-access-token';

    Http::fake([
        "{$graph}/oauth/access_token*" => Http::response(['access_token' => $token]),
        "{$graph}/debug_token*" => Http::response(['data' => [
            'app_id' => $credentials['client_id'],
            'is_valid' => true,
            'expires_at' => 0,
            'scopes' => ['instagram_basic', 'instagram_content_publish', 'instagram_manage_insights'],
        ]]),
        "{$graph}/me?*" => Http::response(['client_business_id' => '4009']),
        "{$graph}/me/assigned_instagram_accounts*" => Http::response(['data' => [
            ['id' => '5001', 'username' => 'my_test_brand'],
            ['id' => '5002', 'username' => 'other_test_brand'],
        ]]),
        "{$graph}/5001?*" => Http::response(['id' => '5001']),
    ]);

    $authorization = $this->actingAs($this->owner)->withCookie($cookie, $macSession)
        ->get($start, $desktop)->assertRedirect()->headers->get('Location');
    parse_str((string) parse_url($authorization, PHP_URL_QUERY), $query);
    expect($authorization)->toStartWith('https://www.facebook.com/dialog/oauth?')
        ->not->toContain($credentials['client_secret'])
        ->and($query['redirect_uri'])->toBe('https://127.0.0.1:8947/accounts/instagram/callback')
        ->and($query['override_default_response_type'])->toBe('true')
        ->and($query['config_id'])->toBe($credentials['config_id']);

    $this->app['auth']->forgetGuards();
    $return = $callback.'?'.http_build_query(['code' => 'one-time-test-code', 'state' => $query['state']]);
    $this->withCookie($cookie, $browserSession)->get($return)
        ->assertOk()
        ->assertSee('goodform://return/social')
        ->assertDontSee('http-equiv="refresh"', false)
        ->assertDontSee('one-time-test-code');
    $this->actingAs($this->owner)->withCookie($cookie, $browserSession)->get($resume, $desktop)
        ->assertRedirect(route('app.workspace.channels'));
    Http::assertNothingSent();
    $this->withCookie($cookie, $macSession)->get($resume, $desktop)->assertRedirect($return);
    $this->get($return, $desktop)->assertRedirect($finish);
    $this->get($finish, $desktop)->assertOk()->assertDontSee($token)
        ->assertInertia(fn (Assert $page) => $page->where('state', 'select')->has('identities', 2));
    finishSocialConnect(Platform::Instagram, ['instagram:5001'])->assertRedirect();

    $account = $this->workspace->socialAccounts()->sole();
    expect($account->username)->toBe('my_test_brand')
        ->and($account->platform_user_id)->toBe('5001')
        ->and($account->usesInstagramUnifiedLogin())->toBeTrue()
        ->and($account->graphApiUrl())->toBe($graph)
        ->and($account->meta['instagram_unified_business_id'])->toBe('4009')
        ->and($account->getRawOriginal('access_token'))->not->toBe($token)
        ->and(app(ConnectionVerifier::class)->verify($account))->toBeTrue();
    Http::assertNotSent(fn ($request) => str_contains($request->url(), '/me/accounts'));
});

test('a Unified Login authorization cannot be exchanged after switching workspaces', function () {
    $this->workspace->forceFill(['goodform_instagram_unified_credentials' => [
        'client_id' => '4191', 'client_secret' => 'test-unified-secret', 'config_id' => '5161',
    ]])->save();
    $base = 'http://127.0.0.1:8946';
    $callback = $base.route('app.social.instagram.callback', absolute: false);
    $cookie = config('session.cookie');
    $session = str_repeat('w', 40);
    $destination = $this->actingAs($this->owner)->withCookie($cookie, $session)
        ->get($base.route('app.social.instagram.connect', absolute: false))
        ->assertRedirect()->headers->get('Location');
    parse_str((string) parse_url($destination, PHP_URL_QUERY), $query);
    $other = Workspace::factory()->create(['account_id' => $this->owner->account_id, 'user_id' => $this->owner->id]);
    $this->owner->update(['current_workspace_id' => $other->id]);

    $this->actingAs($this->owner->fresh())->withCookie($cookie, $session)->get($callback.'?'.http_build_query([
        'state' => $query['state'],
        'code' => 'must-not-be-exchanged',
    ]))->assertRedirect($base.route('app.social.connect.show', Platform::Instagram, absolute: false));

    Http::assertNothingSent();
    expect($this->workspace->socialAccounts()->exists())->toBeFalse()
        ->and($other->socialAccounts()->exists())->toBeFalse();
});

test('partial or empty workspace Instagram credentials are rejected before calling Socialite', function () {
    $this->workspace->forceFill([
        'goodform_instagram_credentials' => ['client_id' => '1234567890', 'client_secret' => ''],
        'goodform_instagram_unified_credentials' => ['client_id' => '4191', 'client_secret' => 'test-unified-secret', 'config_id' => ''],
    ])->save();

    $workspace = $this->workspace->fresh();

    expect(GoodformMacPilot::instagramConfigured($workspace))->toBeFalse()
        ->and(GoodformMacPilot::instagramUnifiedConfigured($workspace))->toBeFalse();

    $base = 'http://127.0.0.1:8946';
    Socialite::shouldReceive('driver')->never();
    Socialite::shouldReceive('buildProvider')->never();

    $this->actingAs($this->owner)
        ->get($base.route('app.social.instagram.connect', absolute: false))
        ->assertRedirect($base.route('app.social.connect.show', Platform::Instagram, absolute: false));
});

test('Unified Login from a standard browser returns via meta refresh and enforces session, workspace, and user-agent isolation', function () {
    $credentials = ['client_id' => '4191', 'client_secret' => 'test-unified-secret', 'config_id' => '5161'];
    $this->workspace->forceFill(['goodform_instagram_unified_credentials' => $credentials])->save();
    $base = 'http://127.0.0.1:8946';
    $start = $base.route('app.social.instagram.connect', absolute: false);
    $callback = $base.route('app.social.instagram.callback', absolute: false);
    $finish = $base.route('app.social.connect.show', Platform::Instagram, absolute: false);
    $resume = $base.route('goodform.desktop.social.resume', absolute: false);
    $cookie = config('session.cookie');
    $initiatorSession = str_repeat('c', 40);
    $otherSession = str_repeat('d', 40);
    $browser = ['User-Agent' => 'Mozilla/5.0 (Macintosh; Intel Mac OS X 10_15_7)'];
    $desktop = ['User-Agent' => 'Mozilla/5.0 GoodformMac/0.1'];
    $graph = InstagramUnifiedLogin::graphUrl();
    $token = 'browser-unified-access-token';

    Http::fake([
        "{$graph}/oauth/access_token*" => Http::response(['access_token' => $token]),
        "{$graph}/debug_token*" => Http::response(['data' => [
            'app_id' => $credentials['client_id'],
            'is_valid' => true,
            'expires_at' => 0,
            'scopes' => ['instagram_basic', 'instagram_content_publish'],
        ]]),
        "{$graph}/me?*" => Http::response(['client_business_id' => '4009']),
        "{$graph}/me/assigned_instagram_accounts*" => Http::response(['data' => [
            ['id' => '5010', 'username' => 'browser_brand'],
        ]]),
        "{$graph}/5010?*" => Http::response(['id' => '5010']),
    ]);

    // 1. Standard browser starts Unified Login -> UA mismatch on resume is rejected.
    $authorization = $this->actingAs($this->owner)->withCookie($cookie, $initiatorSession)
        ->get($start, $browser)->assertRedirect()->headers->get('Location');
    parse_str((string) parse_url($authorization, PHP_URL_QUERY), $query);

    $this->app['auth']->forgetGuards();
    $return = $callback.'?'.http_build_query(['code' => 'browser-code-1', 'state' => $query['state']]);
    $this->withCookie($cookie, $otherSession)->get($return, $browser)
        ->assertOk()
        ->assertSee('<meta http-equiv="refresh" content="0;url='.$resume.'">', false)
        ->assertSee('href="'.$resume.'"', false)
        ->assertDontSee('browser-code-1');
    Http::assertNothingSent();

    // Another session cannot resume it.
    $this->actingAs($this->owner)->withCookie($cookie, $otherSession)->get($resume, $browser)
        ->assertRedirect(route('app.workspace.channels'));
    // A GoodformMac/ UA cannot resume a standard-browser handoff even in the initiator session.
    $this->withCookie($cookie, $initiatorSession)->get($resume, $desktop)
        ->assertRedirect(route('app.workspace.channels'));

    // 2. Fresh standard-browser attempt -> workspace mismatch on resume is rejected.
    $authorization = $this->actingAs($this->owner)->withCookie($cookie, $initiatorSession)
        ->get($start, $browser)->assertRedirect()->headers->get('Location');
    parse_str((string) parse_url($authorization, PHP_URL_QUERY), $query);
    $this->app['auth']->forgetGuards();
    $this->withCookie($cookie, $otherSession)->get($callback.'?'.http_build_query(['code' => 'browser-code-2', 'state' => $query['state']]), $browser)
        ->assertOk();

    $otherWorkspace = Workspace::factory()->create(['account_id' => $this->owner->account_id, 'user_id' => $this->owner->id]);
    $this->owner->update(['current_workspace_id' => $otherWorkspace->id]);
    $this->actingAs($this->owner->fresh())->withCookie($cookie, $initiatorSession)->get($resume, $browser)
        ->assertRedirect(route('app.workspace.channels'));
    $this->owner->update(['current_workspace_id' => $this->workspace->id]);

    // 3. Fresh standard-browser attempt -> matching session + workspace + UA resumes and connects.
    $authorization = $this->actingAs($this->owner->fresh())->withCookie($cookie, $initiatorSession)
        ->get($start, $browser)->assertRedirect()->headers->get('Location');
    parse_str((string) parse_url($authorization, PHP_URL_QUERY), $query);
    $this->app['auth']->forgetGuards();
    $return = $callback.'?'.http_build_query(['code' => 'browser-code-3', 'state' => $query['state']]);
    $this->withCookie($cookie, $otherSession)->get($return, $browser)->assertOk();

    $this->actingAs($this->owner->fresh())->withCookie($cookie, $initiatorSession)->get($resume, $browser)
        ->assertRedirect($return);
    $this->get($return, $browser)->assertRedirect($finish);
    $this->get($finish, $browser)->assertOk()->assertDontSee($token)
        ->assertInertia(fn (Assert $page) => $page->where('state', 'select')->has('identities', 1));
    finishSocialConnect(Platform::Instagram, ['instagram:5010'])->assertRedirect();

    expect($this->workspace->socialAccounts()->sole()->username)->toBe('browser_brand');
});

test('GOODFORM_PUBLIC_URL config override accepts valid https URLs, trims trailing slashes, and rejects invalid URLs', function () {
    $loadConfig = function (?string $value): array {
        $prevEnv = getenv('GOODFORM_PUBLIC_URL');
        $prevServer = $_SERVER['GOODFORM_PUBLIC_URL'] ?? null;
        $prevEnvArr = $_ENV['GOODFORM_PUBLIC_URL'] ?? null;

        if ($value === null) {
            putenv('GOODFORM_PUBLIC_URL');
            unset($_ENV['GOODFORM_PUBLIC_URL'], $_SERVER['GOODFORM_PUBLIC_URL']);
        } else {
            putenv("GOODFORM_PUBLIC_URL={$value}");
            $_ENV['GOODFORM_PUBLIC_URL'] = $_SERVER['GOODFORM_PUBLIC_URL'] = $value;
        }

        try {
            return require config_path('goodform_pilot.php');
        } finally {
            putenv($prevEnv === false ? 'GOODFORM_PUBLIC_URL' : "GOODFORM_PUBLIC_URL={$prevEnv}");
            if ($prevEnvArr === null) {
                unset($_ENV['GOODFORM_PUBLIC_URL']);
            } else {
                $_ENV['GOODFORM_PUBLIC_URL'] = $prevEnvArr;
            }
            if ($prevServer === null) {
                unset($_SERVER['GOODFORM_PUBLIC_URL']);
            } else {
                $_SERVER['GOODFORM_PUBLIC_URL'] = $prevServer;
            }
        }
    };

    expect($loadConfig(null))
        ->toMatchArray([
            'public_url' => null,
            'instagram_unified_redirect' => 'https://127.0.0.1:8947/accounts/instagram/callback',
        ])
        ->and($loadConfig('https://pilot.goodform.test///'))
        ->toMatchArray([
            'public_url' => 'https://pilot.goodform.test',
            'instagram_unified_redirect' => 'https://pilot.goodform.test/accounts/instagram/callback',
        ])
        ->and($loadConfig('http://insecure.goodform.test'))
        ->toMatchArray([
            'public_url' => null,
            'instagram_unified_redirect' => 'https://127.0.0.1:8947/accounts/instagram/callback',
        ])
        ->and($loadConfig('not-a-url'))
        ->toMatchArray([
            'public_url' => null,
            'instagram_unified_redirect' => 'https://127.0.0.1:8947/accounts/instagram/callback',
        ]);
});

test('public tunnel callback routing hands off Unified Login to the local session for both GoodformMac and standard browsers', function () {
    $credentials = ['client_id' => '4191', 'client_secret' => 'test-unified-secret', 'config_id' => '5161'];
    $this->workspace->forceFill(['goodform_instagram_unified_credentials' => $credentials])->save();

    $publicUrl = 'https://tunnel.goodform.test';
    config([
        'goodform_pilot.public_url' => $publicUrl,
        'goodform_pilot.instagram_unified_redirect' => $publicUrl.'/accounts/instagram/callback',
    ]);

    $base = 'http://127.0.0.1:8946';
    $start = $base.route('app.social.instagram.connect', absolute: false);
    $tunnelCallback = $publicUrl.route('app.social.instagram.callback', absolute: false);
    $resume = $base.route('goodform.desktop.social.resume', absolute: false);
    $cookie = config('session.cookie');
    $browserSession = str_repeat('e', 40);
    $macSession = str_repeat('f', 40);
    $browser = ['User-Agent' => 'Mozilla/5.0'];
    $desktop = ['User-Agent' => 'Mozilla/5.0 GoodformMac/0.1'];

    // Standard browser initiates locally -> callback arrives over public tunnel from non-loopback IP.
    $authorization = $this->actingAs($this->owner)->withCookie($cookie, $browserSession)
        ->get($start, $browser)->assertRedirect()->headers->get('Location');
    parse_str((string) parse_url($authorization, PHP_URL_QUERY), $query);
    expect($query['redirect_uri'])->toBe($tunnelCallback);

    $this->app['auth']->forgetGuards();
    $this->withServerVariables(['REMOTE_ADDR' => '203.0.113.10'])
        ->get($tunnelCallback.'?'.http_build_query(['code' => 'tunnel-code-1', 'state' => $query['state']]), $browser)
        ->assertOk()
        ->assertSee('<meta http-equiv="refresh" content="0;url='.$resume.'">', false)
        ->assertDontSee('tunnel-code-1');

    // Wrong host on public callback does not intercept and redirects to login.
    $this->withServerVariables(['REMOTE_ADDR' => '203.0.113.10'])
        ->get('https://wrong-host.test/accounts/instagram/callback?'.http_build_query(['code' => 'x', 'state' => $query['state']]), $browser)
        ->assertRedirect(route('login'));

    // GoodformMac/ initiates locally -> callback arrives over public tunnel -> returns goodform://return/social.
    $this->withServerVariables(['REMOTE_ADDR' => '127.0.0.1']);
    $authorization = $this->actingAs($this->owner)->withCookie($cookie, $macSession)
        ->get($start, $desktop)->assertRedirect()->headers->get('Location');
    parse_str((string) parse_url($authorization, PHP_URL_QUERY), $query);

    $this->app['auth']->forgetGuards();
    $this->withServerVariables(['REMOTE_ADDR' => '203.0.113.10'])
        ->get($tunnelCallback.'?'.http_build_query(['code' => 'tunnel-code-2', 'state' => $query['state']]), $browser)
        ->assertOk()
        ->assertSee('goodform://return/social')
        ->assertDontSee('http-equiv="refresh"', false)
        ->assertDontSee('tunnel-code-2');

    $this->withServerVariables(['REMOTE_ADDR' => '127.0.0.1']);
    $this->actingAs($this->owner)->withCookie($cookie, $macSession)->get($resume, $desktop)
        ->assertRedirect($base.route('app.social.instagram.callback', absolute: false).'?'.http_build_query(['code' => 'tunnel-code-2', 'state' => $query['state']]));
    Http::assertNothingSent();
});
