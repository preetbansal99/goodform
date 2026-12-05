<?php

declare(strict_types=1);

namespace App\Http\Middleware\App;

use App\Services\Social\Meta\InstagramUnifiedLogin;
use Closure;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\Route;
use Symfony\Component\HttpFoundation\Response;

class DesktopSocialAuthorization
{
    public function handle(Request $request, Closure $next): Response
    {
        if (! $this->local($request)
            || preg_match('/\Aapp\.social\.([a-z-]+)\.(connect|authorize|callback)\z/', (string) $request->route()?->getName(), $route) !== 1) {
            return $next($request);
        }

        if ($route[2] === 'callback') {
            return $this->acceptBrowserReturn($request, $route[1]) ?? $next($request);
        }

        $response = $next($request);
        $callback = 'app.social.'.$route[1].'.callback';
        if ($this->desktop($request) && $request->user() && Route::has($callback)) {
            $this->remember($request, $response, $callback);
        }

        return $response;
    }

    public function resume(Request $request): RedirectResponse
    {
        abort_unless($this->local($request) && $this->desktop($request), 404);

        $key = $this->sessionKey($request);
        $result = Cache::lock($key.':lock', 10)->block(3, function () use ($key): mixed {
            Cache::forget($key.':active');

            return Cache::pull($key.':return');
        });

        if (is_string($result)) {
            $handoff = Crypt::decrypt($result);
            if ($handoff['user_id'] === $request->user()->id && $handoff['workspace_id'] === $request->user()->current_workspace_id) {
                return redirect()->route($handoff['callback'], $handoff['parameters']);
            }
        }

        return redirect()->route('app.workspace.channels');
    }

    private function remember(Request $request, Response $response, string $callback): void
    {
        $destination = $response->headers->get('X-Inertia-Location') ?? $response->headers->get('Location', '');
        if (parse_url($destination, PHP_URL_SCHEME) !== 'https') {
            return;
        }

        parse_str((string) parse_url($destination, PHP_URL_QUERY), $parameters);
        $state = $parameters['state'] ?? null;
        $returnAddress = $parameters['redirect_uri'] ?? null;
        $acceptedReturn = $returnAddress === route($callback) || (
            $callback === 'app.social.instagram.callback'
            && $returnAddress === InstagramUnifiedLogin::redirectUrl()
        );
        if (! $this->validState($state) || ! $acceptedReturn) {
            return;
        }

        $key = $this->sessionKey($request);
        $stateKey = $this->stateKey($callback, $state);
        $expiresAt = now()->addMinutes(10);
        Cache::lock($key.':lock', 10)->block(3, function () use ($request, $key, $stateKey, $callback, $expiresAt): void {
            Cache::forget($key.':return');
            Cache::put($stateKey, Crypt::encrypt([
                'session_key' => $key,
                'callback' => $callback,
                'user_id' => $request->user()->id,
                'workspace_id' => $request->user()->current_workspace_id,
            ]), $expiresAt);
            Cache::put($key.':active', $stateKey, $expiresAt);
        });
    }

    private function acceptBrowserReturn(Request $request, string $network): ?Response
    {
        $state = $request->query('state');
        if ($this->desktop($request) || ! $this->validState($state)) {
            return null;
        }

        $stateKey = $this->stateKey('app.social.'.$network.'.callback', $state);
        $pending = Cache::get($stateKey);
        if (! is_string($pending)) {
            return null;
        }

        $attempt = Crypt::decrypt($pending);
        $key = $attempt['session_key'];
        $parameters = array_filter($request->only(['code', 'state', 'error', 'error_reason', 'error_description', 'scope']),
            fn (mixed $value): bool => is_string($value) && strlen($value) <= 4096);

        $accepted = Cache::lock($key.':lock', 10)->block(3, function () use ($key, $stateKey, $attempt, $parameters): bool {
            if (Cache::get($key.':active') !== $stateKey) {
                return false;
            }

            Cache::add($key.':return', Crypt::encrypt([...$attempt, 'parameters' => $parameters]), now()->addMinutes(5));

            return true;
        });

        if (! $accepted) {
            return null;
        }

        return response()->view('goodform.authorization-return', [
            'message' => 'Return to Goodform to finish connecting your channel.',
            'returnUrl' => 'goodform://return/social',
        ])->header('Cache-Control', 'no-store')->header('Referrer-Policy', 'no-referrer');
    }

    private function local(Request $request): bool
    {
        return $request->getScheme() === 'http' && $request->getHost() === '127.0.0.1'
            && $request->ip() === '127.0.0.1';
    }

    private function desktop(Request $request): bool
    {
        return str_contains((string) $request->userAgent(), 'GoodformMac/');
    }

    private function sessionKey(Request $request): string
    {
        return 'goodform-desktop:oauth:session:'.hash('sha256', $request->session()->getId());
    }

    private function stateKey(string $callback, string $state): string
    {
        return 'goodform-desktop:oauth:state:'.hash('sha256', $callback.':'.$state);
    }

    private function validState(mixed $state): bool
    {
        return is_string($state) && strlen($state) >= 16 && strlen($state) <= 1024;
    }
}
