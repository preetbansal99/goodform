<?php

declare(strict_types=1);

namespace App\Http\Controllers\Auth;

use App\Enums\SocialAccount\Platform as SocialPlatform;
use App\Exceptions\SocialAccount\ConnectFlowException;
use App\Models\Workspace;
use App\Services\Social\Meta\InstagramUnifiedLogin;
use App\Socialite\InstagramProvider;
use App\Support\GoodformMacPilot;
use App\Support\Social\PendingConnection;
use Exception;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;
use Inertia\Inertia;
use Laravel\Socialite\Facades\Socialite;
use Symfony\Component\HttpFoundation\Response;

class InstagramController extends SocialController
{
    private const string UNIFIED_ATTEMPT = 'goodform_instagram_unified_attempt';

    protected string $driver = 'instagram';

    protected SocialPlatform $platform = SocialPlatform::Instagram;

    public function connect(Request $request): Response
    {
        $this->ensurePlatformEnabled();

        $workspace = $request->user()->currentWorkspace;

        $this->authorize('manageAccounts', $workspace);

        $this->rememberConnectSession($request, $workspace);
        $request->session()->forget(self::UNIFIED_ATTEMPT);

        if (GoodformMacPilot::isLocal($request)) {
            return $this->connectPilot($request, $workspace);
        }

        return $this->connectLegacy($request, $workspace);
    }

    private function connectLegacy(Request $request, Workspace $workspace): Response
    {
        $driver = $this->pilotDriver($request, $workspace);
        if ($driver === null) {
            $this->ensureProviderCredentials($this->driver, ConnectFlowException::INSTAGRAM_SETUP_REQUIRED);
            $driver = Socialite::driver($this->driver);
        }

        $url = $driver
            ->scopes($this->consentScopes())
            ->redirect()
            ->getTargetUrl();

        return Inertia::location($url);
    }

    public function callback(Request $request): RedirectResponse
    {
        if ($request->session()->has(self::UNIFIED_ATTEMPT)) {
            return $this->unifiedCallback($request);
        }

        $workspace = $this->connectWorkspace($request);

        try {
            $driver = $this->pilotDriver($request, $workspace) ?? Socialite::driver($this->driver);
            $socialUser = $driver->user();

            $scopes = $this->reportedScopes($socialUser->approvedScopes);

            return $this->refusalForMissingPublishScopes($scopes) ?? $this->offerIdentities($workspace, [
                PendingConnection::identity(
                    $this->platform,
                    (string) $socialUser->getId(),
                    $socialUser->getName() ?? $socialUser->getNickname(),
                    $socialUser->getNickname(),
                    $socialUser->getAvatar(),
                    $this->platform->identityType()->value,
                    [
                        'username' => $socialUser->getNickname(),
                        'display_name' => $socialUser->getName() ?? $socialUser->getNickname(),
                        'access_token' => $socialUser->token,
                        'refresh_token' => $socialUser->refreshToken,
                        'token_expires_at' => now()->addSeconds($socialUser->expiresIn ?? $this->platform->defaultTokenTtlSeconds()),
                        'scopes' => $scopes,
                        'meta' => [
                            'account_type' => data_get($socialUser->user, 'account_type'),
                            'ig_user_id' => transform(data_get($socialUser->user, 'user_id'), fn (mixed $userId): string => (string) $userId),
                        ],
                    ],
                ),
            ], $this->reconnectAccount($workspace));
        } catch (Exception $e) {
            Log::error('Instagram OAuth Error', [
                'exception_type' => $e::class,
            ]);

            return $this->failConnection('error_connecting');
        }
    }

    private function connectPilot(Request $request, Workspace $workspace): Response
    {
        $unified = GoodformMacPilot::instagramUnifiedConfigured($workspace);
        if ($request->query('login') !== 'legacy' && $unified) {
            $state = Str::random(48);
            $credentials = $workspace->goodform_instagram_unified_credentials;
            $request->session()->forget('state');
            $request->session()->put(self::UNIFIED_ATTEMPT, [
                'state' => $state,
                'user_id' => $request->user()->id,
                'workspace_id' => $workspace->id,
                'credentials_hash' => hash('sha256', json_encode($credentials, JSON_THROW_ON_ERROR)),
                'expires_at' => now()->addMinutes(10)->getTimestamp(),
            ]);

            return Inertia::location(app(InstagramUnifiedLogin::class)->authorizationUrl($credentials, $state));
        }

        if ($request->query('login') === 'unified' || ! GoodformMacPilot::instagramConfigured($workspace)) {
            throw new ConnectFlowException(ConnectFlowException::INSTAGRAM_SETUP_REQUIRED, $this->platform);
        }

        return $this->connectLegacy($request, $workspace);
    }

    private function unifiedCallback(Request $request): RedirectResponse
    {
        $attempt = $request->session()->get(self::UNIFIED_ATTEMPT);
        $state = $request->query('state');

        if (! GoodformMacPilot::isLocal($request) || ! is_string($state) || ! hash_equals($attempt['state'], $state)
            || $attempt['expires_at'] <= now()->getTimestamp() || $attempt['user_id'] !== $request->user()->id
            || $attempt['workspace_id'] !== $request->user()->current_workspace_id
            || $attempt['workspace_id'] !== PendingConnection::current()?->workspaceId()) {
            throw new ConnectFlowException(ConnectFlowException::SESSION_EXPIRED, $this->platform);
        }

        $request->session()->forget(self::UNIFIED_ATTEMPT);
        $workspace = $this->connectWorkspace($request);
        $credentials = $workspace->goodform_instagram_unified_credentials;
        $code = $request->query('code');

        if (! is_string($code) || blank($code) || strlen($code) > 4096) {
            return $this->failConnection('error_connecting');
        }

        if ($credentials === null || $attempt['credentials_hash'] !== hash('sha256', json_encode($credentials, JSON_THROW_ON_ERROR))) {
            return $this->failConnection(ConnectFlowException::SESSION_EXPIRED);
        }

        try {
            $grant = app(InstagramUnifiedLogin::class)->exchange($credentials, $code);
            $scopes = $grant['scopes'];

            if (! in_array('instagram_basic', $scopes, true) || ! in_array('instagram_content_publish', $scopes, true)) {
                return $this->redirectForMissingPublishPermission($scopes);
            }

            $identities = $this->unifiedIdentities($grant, $credentials['config_id']);
            if ($identities === []) {
                return $this->failConnection('wrong_account');
            }

            return $this->offerIdentities($workspace, $identities, $this->reconnectAccount($workspace));
        } catch (Exception $e) {
            Log::warning('Instagram Unified Login failed', ['exception_type' => $e::class]);

            return $this->failConnection('error_connecting');
        }
    }

    /**
     * @param  array{token: string, business_id: string, expires_at: ?int, scopes: list<string>, accounts: list<array<string, mixed>>}  $grant
     * @return list<array<string, mixed>>
     */
    private function unifiedIdentities(array $grant, string $configId): array
    {
        $identities = [];
        foreach ($grant['accounts'] as $account) {
            $id = (string) data_get($account, 'id');
            $username = data_get($account, 'username');
            if (! ctype_digit($id) || ! is_string($username) || blank($username)) {
                continue;
            }

            $identities[$id] = PendingConnection::identity(
                $this->platform,
                $id,
                $username,
                $username,
                null,
                $this->platform->identityType()->value,
                [
                    'username' => $username,
                    'display_name' => $username,
                    'access_token' => $grant['token'],
                    'refresh_token' => null,
                    'token_expires_at' => $grant['expires_at'] === null ? null : now()->setTimestamp($grant['expires_at']),
                    'scopes' => $grant['scopes'],
                    'meta' => [
                        'ig_user_id' => $id,
                        'instagram_unified_business_id' => $grant['business_id'],
                        'instagram_unified_config_id' => $configId,
                    ],
                ],
                keepsAvatar: true,
            );
        }

        return array_values($identities);
    }

    private function pilotDriver(Request $request, Workspace $workspace): ?InstagramProvider
    {
        if (! GoodformMacPilot::isLocal($request)) {
            return null;
        }

        $credentials = $workspace->goodform_instagram_credentials;
        if (! filled(data_get($credentials, 'client_id')) || ! filled(data_get($credentials, 'client_secret'))) {
            return null;
        }

        return Socialite::buildProvider(InstagramProvider::class, [
            ...$credentials,
            'redirect' => route('app.social.instagram.callback'),
        ]);
    }
}
