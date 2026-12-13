<?php

declare(strict_types=1);

namespace App\Services;

use App\Exceptions\ChatGptPlanException;
use App\Models\GoodformChatGptConnection;
use Firebase\JWT\JWK;
use Firebase\JWT\JWT;
use Illuminate\Http\Client\PendingRequest;
use Illuminate\JsonSchema\JsonSchema;
use Illuminate\JsonSchema\JsonSchemaTypeFactory;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use JsonException;
use Laravel\Ai\Contracts\Agent;
use Laravel\Ai\Contracts\HasStructuredOutput;
use RuntimeException;

class ChatGptPlan
{
    public const string ISSUER = 'https://auth.openai.com';

    public const string RESOURCE = 'https://api.openai.com/v1';

    public const string MANAGE_USAGE = 'https://chatgpt.com/settings/usage';

    public const string PROVIDER = 'chatgpt-plan';

    private const string PLAN_SCOPE = 'chatgpt.tokens.use.direct';

    public static function available(): bool
    {
        return (bool) config('goodform_brain.chatgpt_plan')
            && preg_match('~\Ahttp://127\.0\.0\.1(?::[0-9]+)?/?\z~', (string) config('app.url')) === 1;
    }

    public function connection(string $workspaceId, string $userId): ?GoodformChatGptConnection
    {
        return GoodformChatGptConnection::query()->forAuthor($workspaceId, $userId)->first();
    }

    /** @return array<string, mixed> */
    public function authorize(string $clientId, #[\SensitiveParameter] string $code, #[\SensitiveParameter] string $verifier, string $redirectUri, string $nonce): array
    {
        $tokens = $this->tokenRequest($clientId, [
            'grant_type' => 'authorization_code',
            'code' => $code,
            'code_verifier' => $verifier,
            'redirect_uri' => $redirectUri,
        ]);
        $idToken = $tokens['id_token'] ?? '';
        $jwks = $this->http()->get(self::ISSUER.'/.well-known/jwks.json');
        if (! $jwks->successful() || ! is_string($idToken) || $idToken === '') {
            throw new RuntimeException('ChatGPT sign-in could not be verified.');
        }

        $identity = JWT::decode($idToken, JWK::parseKeySet($jwks->json(), 'RS256'));
        $audiences = (array) ($identity->aud ?? []);
        if (($identity->iss ?? null) !== self::ISSUER
            || ! in_array($clientId, $audiences, true)
            || (isset($identity->azp) && $identity->azp !== $clientId)
            || (count($audiences) > 1 && ($identity->azp ?? null) !== $clientId)
            || ! is_int($identity->iat ?? null)
            || $identity->iat > now()->timestamp + 5
            || ! is_int($identity->exp ?? null)
            || ($identity->nonce ?? null) !== $nonce
            || ! is_string($identity->sub ?? null)
            || $identity->sub === '') {
            throw new RuntimeException('ChatGPT sign-in did not match the requested connection.');
        }

        $registration = $this->withTokens($tokens, [
            'client_id' => $clientId,
            'subject' => $identity->sub,
            'email' => is_string($identity->email ?? null) ? $identity->email : null,
        ]);

        if (in_array(self::PLAN_SCOPE, $registration['scopes'], true) && filled($registration['access_token'])) {
            $registration['model'] = $this->selectModel($registration['access_token']);
        }

        return $registration;
    }

    public function revoke(#[\SensitiveParameter] array $registration): bool
    {
        if (blank($registration['refresh_token'] ?? null)) {
            return true;
        }

        $discovery = $this->http()->get(self::ISSUER.'/.well-known/openid-configuration');
        $endpoint = $discovery->json('revocation_endpoint');
        if (! $discovery->successful() || ! is_string($endpoint) || ! str_starts_with($endpoint, self::ISSUER.'/')) {
            return false;
        }

        return $this->http()->asForm()->post($endpoint, [
            'client_id' => $registration['client_id'],
            'token' => $registration['refresh_token'],
            'token_type_hint' => 'refresh_token',
        ])->successful();
    }

    /** @return array<string, mixed> */
    public function generate(
        GoodformChatGptConnection $connection,
        string $expectedClient,
        string $model,
        Agent&HasStructuredOutput $agent,
        string $schemaName,
        string $input,
        ?string $imageUrl = null,
        bool $allowModelSelection = false,
    ): array {
        $token = $this->accessToken($connection, $expectedClient);
        if ($connection->registration['model'] !== $model && (! $allowModelSelection || ! in_array($model, $this->availableModels($connection), true))) {
            throw new ChatGptPlanException('Choose an available model and try again.', 403);
        }

        $content = $input;
        if ($imageUrl !== null) {
            $content = [
                ['type' => 'input_text', 'text' => $input],
                ['type' => 'input_image', 'image_url' => $imageUrl, 'detail' => 'low'],
            ];
        }
        $response = $this->http()->withToken($token)->replaceHeaders(['Accept' => 'text/event-stream'])
            ->timeout(90)->withOptions(['stream' => true, 'read_timeout' => 20])
            ->post(self::RESOURCE.'/responses', [
                'model' => $model,
                'instructions' => $agent->instructions(),
                'input' => [['role' => 'user', 'content' => $content]],
                'text' => ['format' => [
                    'type' => 'json_schema',
                    'name' => $schemaName,
                    'strict' => true,
                    'schema' => JsonSchema::object($agent->schema(new JsonSchemaTypeFactory))->withoutAdditionalProperties()->toArray(),
                ]],
                'store' => false,
                'stream' => true,
            ]);

        if (! $response->successful()) {
            $response->toPsrResponse()->getBody()->close();
            Log::warning('Goodform ChatGPT inference rejected.', ['status' => $response->status()]);

            throw match ($response->status()) {
                400, 422 => new ChatGptPlanException($imageUrl === null
                    ? 'ChatGPT could not use this request. Prepare a new brief and try again.'
                    : 'ChatGPT could not use this image preview. Prepare a new brief with the image unchecked or choose a different post.'),
                401 => new ChatGptPlanException('Reconnect ChatGPT in Brain Studio and allow plan usage.', 401),
                403 => new ChatGptPlanException('ChatGPT couldn’t grant plan access. Check your account and permissions in ChatGPT.', 403),
                429 => new ChatGptPlanException('ChatGPT reached a usage limit. Check Manage usage in Brain Studio.', 429),
                default => new ChatGptPlanException('ChatGPT couldn’t complete this request. Try again later.'),
            };
        }

        $body = $response->toPsrResponse()->getBody();
        $buffer = '';
        $text = '';
        $bytes = 0;

        try {
            while (! $body->eof()) {
                $chunk = $body->read(8192);
                $bytes += strlen($chunk);
                if ($chunk === '' || $bytes > 2_000_000) {
                    break;
                }

                $buffer .= $chunk;
                while (($end = strpos($buffer, "\n")) !== false) {
                    $line = rtrim(substr($buffer, 0, $end), "\r");
                    $buffer = substr($buffer, $end + 1);
                    if (! str_starts_with($line, 'data:')) {
                        continue;
                    }

                    $event = json_decode(ltrim(substr($line, 5)), true);
                    $type = $event['type'] ?? null;
                    if ($type === 'response.output_text.delta') {
                        $text .= (string) ($event['delta'] ?? '');
                    }
                    if ($type === 'response.completed') {
                        return $this->result($text);
                    }
                    if (in_array($type, ['response.failed', 'response.incomplete', 'error'], true)) {
                        throw new ChatGptPlanException('ChatGPT couldn’t complete this request. Try again later.');
                    }
                }
            }
        } finally {
            $body->close();
        }

        throw new ChatGptPlanException('ChatGPT stopped before completing the request.');
    }

    /** @return array<string, mixed> */
    private function result(string $text): array
    {
        try {
            $result = json_decode($text, true, flags: JSON_THROW_ON_ERROR);
        } catch (JsonException) {
            throw new ChatGptPlanException('ChatGPT did not return a valid result.');
        }
        if (! is_array($result)) {
            throw new ChatGptPlanException('ChatGPT did not return a valid result.');
        }

        return $result;
    }

    private function accessToken(GoodformChatGptConnection $connection, string $expectedClient): string
    {
        return Cache::lock('goodform-chatgpt:refresh:'.$connection->id, 35)->block(15, function () use ($connection, $expectedClient): string {
            $connection->refresh();
            $current = $connection->registration;
            if (! $connection->canGenerate() || $current['client_id'] !== $expectedClient) {
                throw new ChatGptPlanException('Reconnect ChatGPT in Brain Studio.', 401);
            }

            if (blank($current['access_token']) || ($current['expires_at'] <= now()->addSeconds(90)->timestamp && filled($current['refresh_token']))) {
                try {
                    $tokens = $this->tokenRequest($current['client_id'], [
                        'grant_type' => 'refresh_token',
                        'refresh_token' => $current['refresh_token'],
                    ]);
                } catch (ChatGptPlanException $exception) {
                    if ($exception->getCode() === 401) {
                        unset($current['access_token'], $current['refresh_token'], $current['expires_at']);
                        $current['status'] = 'awaiting_reauth';
                        $connection->update(['registration' => $current]);
                    }

                    throw $exception;
                }
                $current = $this->withTokens($tokens, $current);
                $current['status'] = 'connected';
                $connection->update(['registration' => $current]);
                if (! $connection->canGenerate()) {
                    throw new ChatGptPlanException('Reconnect ChatGPT in Brain Studio and allow plan usage.', 401);
                }
            }

            return $current['access_token'];
        });
    }

    public function availableModels(GoodformChatGptConnection $connection): array
    {
        return Cache::remember('goodform-chat-models:'.$connection->id.':'.sha1($connection->registration['subject'] ?? $connection->id), 300, function () use ($connection): array {
            $token = $this->accessToken($connection, $connection->registration['client_id']);

            return array_values(array_unique([$connection->registration['model'], ...$this->catalog($token)]));
        });
    }

    private function selectModel(string $token): ?string
    {
        $models = collect($this->catalog($token));
        $preferred = (string) config('goodform_brain.model');

        return $models->containsStrict($preferred) ? $preferred : $models->first();
    }

    private function catalog(string $token): array
    {
        $catalog = $this->http()->withToken($token)->get(self::RESOURCE.'/models');
        if (! $catalog->successful()) {
            return [];
        }

        return collect($catalog->json('models'))->filter(fn (mixed $entry): bool => is_array($entry)
            && ($entry['visibility'] ?? null) === 'list' && is_string($entry['slug'] ?? null))->pluck('slug')->all();
    }

    /** @return array<string, mixed> */
    private function tokenRequest(string $clientId, #[\SensitiveParameter] array $grant): array
    {
        $response = $this->http()->asForm()->post(self::ISSUER.'/api/accounts/oauth/token', [
            ...$grant,
            'client_id' => $clientId,
            'resource' => self::RESOURCE,
        ]);
        $result = $response->json();
        if (! $response->successful() || ! is_array($result)) {
            $error = data_get($result, 'error.code', data_get($result, 'error'));
            if ($grant['grant_type'] === 'refresh_token' && in_array($error, [
                'invalid_grant', 'invalid_refresh_token', 'token_expired', 'refresh_token_expired',
                'refresh_token_invalidated', 'refresh_token_reused',
            ], true)) {
                throw new ChatGptPlanException('Your ChatGPT connection expired. Reconnect in Brain Studio.', 401);
            }

            Log::warning('Goodform ChatGPT authorization request rejected.', ['status' => $response->status()]);
            throw new ChatGptPlanException('ChatGPT couldn’t complete sign-in. Try again from Brain Studio.');
        }

        return $result;
    }

    /** @return array<string, mixed> */
    private function withTokens(#[\SensitiveParameter] array $tokens, #[\SensitiveParameter] array $registration): array
    {
        return [
            ...$registration,
            'access_token' => $tokens['access_token'] ?? null,
            'refresh_token' => $tokens['refresh_token'] ?? $registration['refresh_token'] ?? null,
            'expires_at' => now()->timestamp + (int) ($tokens['expires_in'] ?? 0),
            'scopes' => isset($tokens['scope']) ? explode(' ', (string) $tokens['scope']) : ($registration['scopes'] ?? []),
        ];
    }

    private function http(): PendingRequest
    {
        return Http::acceptJson()->connectTimeout(5)->timeout(12)->withoutRedirecting();
    }
}
