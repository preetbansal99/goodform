<?php

declare(strict_types=1);

namespace App\Services\Social\Meta;

use Illuminate\Http\Client\PendingRequest;
use Illuminate\Support\Facades\Http;
use RuntimeException;

class InstagramUnifiedLogin
{
    public static function redirectUrl(): string
    {
        return config('goodform_pilot.instagram_unified_redirect');
    }

    public static function graphUrl(): string
    {
        return config('goodform_pilot.instagram_unified_graph');
    }

    /** @param array{client_id: string, client_secret: string, config_id: string} $credentials */
    public function authorizationUrl(array $credentials, string $state): string
    {
        return 'https://www.facebook.com/dialog/oauth?'.http_build_query([
            'client_id' => $credentials['client_id'],
            'config_id' => $credentials['config_id'],
            'redirect_uri' => self::redirectUrl(),
            'display' => 'popup',
            'override_default_response_type' => 'true',
            'response_type' => 'code',
            'prompt' => 'login',
            'state' => $state,
        ], encoding_type: PHP_QUERY_RFC3986);
    }

    /**
     * @param  array{client_id: string, client_secret: string, config_id: string}  $credentials
     * @return array{token: string, business_id: string, expires_at: ?int, scopes: list<string>, accounts: list<array<string, mixed>>}
     */
    public function exchange(array $credentials, string $code): array
    {
        $graph = self::graphUrl();
        $token = $this->http()->get("{$graph}/oauth/access_token", [
            'client_id' => $credentials['client_id'],
            'client_secret' => $credentials['client_secret'],
            'redirect_uri' => self::redirectUrl(),
            'code' => $code,
        ])->throw()->json('access_token');

        if (! is_string($token) || blank($token)) {
            throw new RuntimeException('Meta did not return an access token.');
        }

        $appToken = $credentials['client_id'].'|'.$credentials['client_secret'];
        $debug = $this->http()->withToken($appToken)
            ->get("{$graph}/debug_token", ['input_token' => $token])->throw();

        if ($debug->json('data.is_valid') !== true || (string) $debug->json('data.app_id') !== $credentials['client_id']) {
            throw new RuntimeException('Meta did not validate the login for this app.');
        }

        $businessId = (string) $this->http()->withToken($token)
            ->get("{$graph}/me", ['fields' => 'client_business_id'])->throw()->json('client_business_id');

        if (! ctype_digit($businessId)) {
            throw new RuntimeException('Meta did not return the selected business portfolio.');
        }

        $scopes = array_values(array_filter((array) $debug->json('data.scopes', []), is_string(...)));
        $expiresAt = min(array_filter([
            (int) $debug->json('data.expires_at'),
            (int) $debug->json('data.data_access_expires_at'),
            PHP_INT_MAX,
        ], fn (int $timestamp): bool => $timestamp > 0));

        if ($expiresAt <= now()->getTimestamp()) {
            throw new RuntimeException('Meta returned an expired authorization.');
        }

        return [
            'token' => $token,
            'business_id' => $businessId,
            'expires_at' => $expiresAt === PHP_INT_MAX ? null : $expiresAt,
            'scopes' => $scopes,
            'accounts' => GraphPaginator::all("{$graph}/me/assigned_instagram_accounts", [
                'access_token' => $token,
                'fields' => 'id,username',
            ], microtime(true) + 10),
        ];
    }

    private function http(): PendingRequest
    {
        return Http::acceptJson()->withoutRedirecting()->connectTimeout(4)->timeout(8);
    }
}
