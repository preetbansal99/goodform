<?php

declare(strict_types=1);

namespace App\Http\Controllers\App;

use App\Exceptions\ChatGptPlanException;
use App\Http\Controllers\Controller;
use App\Models\GoodformChatGptConnection;
use App\Models\User;
use App\Models\Workspace;
use App\Services\ChatGptPlan;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Str;
use Inertia\Inertia;
use Symfony\Component\HttpFoundation\Response;
use Throwable;

class GoodformChatGptController extends Controller
{
    public function permissions(Request $request, ChatGptPlan $plan): RedirectResponse
    {
        $this->ensureLocal($request);
        $user = $request->user();
        $workspace = $user->currentWorkspace;
        $this->authorize('view', $workspace);
        $connection = $plan->connection($workspace->id, $user->id);
        abort_unless($connection?->canGenerate(), 409);
        $keys = GoodformChatGptConnection::PERMISSIONS;
        $request->validate(array_fill_keys($keys, ['required', 'boolean']));
        $connection->permissions = collect($keys)->mapWithKeys(fn (string $key): array => [$key => $request->boolean($key)])->all();
        $connection->save();

        return back();
    }

    public function connect(Request $request, ChatGptPlan $plan): Response
    {
        $this->ensureLocal($request);
        $user = $request->user();
        $workspace = $user->currentWorkspace;
        $this->authorize('view', $workspace);

        $connection = $plan->connection($workspace->id, $user->id);
        $registration = $connection?->registration ?? [];
        $client = $registration['client_id'] ?? null;
        $state = bin2hex(random_bytes(32));
        $nonce = bin2hex(random_bytes(32));
        $verifier = bin2hex(random_bytes(32));
        $callback = rtrim((string) config('app.url'), '/').route('goodform.brain.chatgpt.callback', absolute: false);
        $key = $this->stateKey($workspace->id, $user->id);

        Cache::lock($key.':lock', 50)->block(5, function () use ($key, $state, $nonce, $verifier, $callback, $client, $registration, $workspace, $user): void {
            Cache::put($key, hash('sha256', $state), now()->addMinutes(10));
            Cache::put('goodform-chatgpt:state:'.hash('sha256', $state), Crypt::encrypt([
                'user_id' => $user->id,
                'workspace_id' => $workspace->id,
                'nonce' => $nonce,
                'verifier' => $verifier,
                'callback' => $callback,
                'client_id' => $client,
                'subject' => $registration['subject'] ?? null,
            ]), now()->addMinutes(10));
        });

        $authorizationUrl = ChatGptPlan::ISSUER.'/api/accounts/authorize?'.http_build_query([
            'client_id' => $client ?? 'dynamic_agent_client',
            'agent_name_hint' => $client === null ? 'Goodform' : null,
            'ext_agent_host_id' => $this->hostId(),
            'response_type' => 'code',
            'redirect_uri' => $callback,
            'scope' => 'openid profile email offline_access resource.invoke chatgpt.tokens.use.direct',
            'resource' => ChatGptPlan::RESOURCE,
            'prompt' => $client !== null && ! $connection->canGenerate() ? 'consent' : null,
            'state' => $state,
            'nonce' => $nonce,
            'code_challenge_method' => 'S256',
            'code_challenge' => rtrim(strtr(base64_encode(hash('sha256', $verifier, true)), '+/', '-_'), '='),
        ], encoding_type: PHP_QUERY_RFC3986);

        if ($request->expectsJson()) {
            return response()->json(['authorization_url' => $authorizationUrl])->header('Cache-Control', 'no-store');
        }

        return Inertia::location($authorizationUrl)->header('Cache-Control', 'no-store');
    }

    public function callback(Request $request, ChatGptPlan $plan): Response
    {
        $this->ensureLocal($request);
        $state = $request->query('state');
        $code = $request->query('code');
        $client = $request->query('client_id');
        $message = 'This ChatGPT sign-in could not be completed. Return to Goodform and start again.';

        if ($request->query() === []) {
            return response()->view('goodform.authorization-return', [
                'message' => $request->session()->pull('goodform.chatgpt_return', $message),
                'returnUrl' => 'goodform://return/chatgpt',
            ])
                ->header('Cache-Control', 'no-store')
                ->header('Referrer-Policy', 'no-referrer');
        }

        if (is_string($state) && preg_match('/\A[0-9a-f]{64}\z/', $state) === 1) {
            try {
                $message = $this->completeSignIn($plan, hash('sha256', $state), $code, $client, $request->query('error')) ?? $message;
            } catch (ChatGptPlanException $exception) {
                $message = $exception->getMessage();
            } catch (Throwable) {
                // Authorization codes, state and provider responses are sensitive.
            }
        }

        return redirect()->route('goodform.brain.chatgpt.callback', status: 303)
            ->with('goodform.chatgpt_return', $message)
            ->header('Cache-Control', 'no-store')
            ->header('Referrer-Policy', 'no-referrer');
    }

    public function disconnect(Request $request, ChatGptPlan $plan): RedirectResponse
    {
        $this->ensureLocal($request);
        $user = $request->user();
        $workspace = $user->currentWorkspace;
        $this->authorize('view', $workspace);
        $key = $this->stateKey($workspace->id, $user->id);

        $revoked = Cache::lock($key.':lock', 50)->block(5, function () use ($plan, $workspace, $user, $key): bool {
            Cache::forget($key);
            $connection = $plan->connection($workspace->id, $user->id);
            if ($connection === null) {
                return true;
            }

            return Cache::lock('goodform-chatgpt:refresh:'.$connection->id, 35)->block(15, function () use ($connection, $plan): bool {
                $connection->refresh();
                $registration = $connection->registration;
                try {
                    return $plan->revoke($registration);
                } catch (Throwable) {
                    return false;
                } finally {
                    unset($registration['access_token'], $registration['refresh_token'], $registration['scopes'], $registration['model']);
                    $connection->update(['registration' => $registration]);
                }
            });
        });

        $redirect = redirect()->route('goodform.brain.index');
        if (! $revoked) {
            $redirect->withErrors(['chatgpt' => 'Disconnected in Goodform. To finish revoking access, remove Goodform in ChatGPT settings.']);
        }

        return $redirect;
    }

    private function completeSignIn(ChatGptPlan $plan, string $stateHash, mixed $code, mixed $client, mixed $error): ?string
    {
        $attemptKey = 'goodform-chatgpt:state:'.$stateHash;
        $protected = Cache::get($attemptKey);
        if (! is_string($protected)) {
            return null;
        }

        $attempt = Crypt::decrypt($protected);
        $key = $this->stateKey($attempt['workspace_id'], $attempt['user_id']);

        return Cache::lock($key.':lock', 50)->block(5, function () use ($plan, $attempt, $attemptKey, $key, $stateHash, $code, $client, $error): ?string {
            if (Cache::get($key) !== $stateHash) {
                return null;
            }
            Cache::forget($key);
            Cache::forget($attemptKey);

            if ($error === 'access_denied') {
                return 'ChatGPT sign-in was canceled. Return to Goodform when you’re ready.';
            }

            $expectedClient = $attempt['client_id'];
            $issuedClient = $expectedClient ?? $client;
            if ($error !== null || ! is_string($code) || blank($code) || strlen($code) > 4096
                || ! is_string($issuedClient) || preg_match('/\Aoaiapp_[a-zA-Z0-9_-]{1,200}\z/', $issuedClient) !== 1
                || ($expectedClient !== null && $client !== null && $client !== $expectedClient)) {
                return null;
            }

            $user = User::find($attempt['user_id']);
            $workspace = Workspace::find($attempt['workspace_id']);
            if ($user === null || $workspace === null || Gate::forUser($user)->denies('view', $workspace)) {
                return null;
            }

            $registration = $plan->authorize($issuedClient, $code, $attempt['verifier'], $attempt['callback'], $attempt['nonce']);
            if ($attempt['subject'] !== null && $attempt['subject'] !== $registration['subject']) {
                return null;
            }

            $connection = GoodformChatGptConnection::query()->firstOrNew(['workspace_id' => $workspace->id, 'user_id' => $user->id]);
            $save = fn () => $connection->fill(['registration' => $registration])->save();
            if ($connection->exists) {
                Cache::lock('goodform-chatgpt:refresh:'.$connection->id, 35)->block(15, $save);
            } else {
                $save();
            }

            return $connection->canGenerate()
                ? 'ChatGPT plan connected. Return to Goodform to continue in Brain Studio.'
                : 'ChatGPT signed in. Plan usage or an eligible model is unavailable. Check your ChatGPT settings and reconnect in Goodform.';
        });
    }

    private function ensureLocal(Request $request): void
    {
        abort_unless(ChatGptPlan::available() && $request->getHost() === '127.0.0.1' && $request->ip() === '127.0.0.1', 404);
    }

    private function stateKey(string $workspaceId, string $userId): string
    {
        return 'goodform-chatgpt:pending:'.$workspaceId.':'.$userId;
    }

    private function hostId(): string
    {
        $path = storage_path('app/private/goodform-chatgpt-host-id');

        return Cache::lock('goodform-chatgpt:host-id', 10)->block(5, function () use ($path): string {
            if (! File::exists($path)) {
                File::ensureDirectoryExists(dirname($path), 0700);
                File::replace($path, 'urn:uuid:'.Str::uuid(), 0600);
            }

            return trim(File::get($path));
        });
    }
}
