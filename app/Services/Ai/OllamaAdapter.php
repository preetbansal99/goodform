<?php

declare(strict_types=1);

namespace App\Services\Ai;

use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use RuntimeException;

/**
 * Hardened Ollama client adapter with bounded connect/read timeouts,
 * explicit num_ctx & keep_alive, pre-flight token estimation, and cached health probes.
 */
final class OllamaAdapter
{
    public const int CONNECT_TIMEOUT_SECONDS = 3;

    public const int READ_TIMEOUT_SECONDS = 120;

    public const int HEALTH_CACHE_TTL_SECONDS = 20;

    public const string DEFAULT_KEEP_ALIVE = '10m';

    public const int DEFAULT_NUM_CTX = 16384;

    private readonly string $baseUrl;

    public function __construct(?string $baseUrl = null)
    {
        $configured = $baseUrl ?? (string) config('ai.providers.ollama.url', '');
        $this->baseUrl = rtrim(trim($configured), '/');
    }

    public static function fromConfig(): self
    {
        return new self;
    }

    /**
     * Conservative pre-flight token estimator (1 token ~ 3.5 chars + framing overhead).
     *
     * @param  list<array<string, mixed>>  $messages
     */
    public static function estimateTokens(array $messages): int
    {
        $chars = 0;
        foreach ($messages as $message) {
            $content = $message['content'] ?? '';
            $chars += is_string($content) ? strlen($content) : strlen((string) json_encode($content));
            $chars += 24;
        }

        return (int) ceil($chars / 3.5);
    }

    /**
     * Build hardened Ollama chat payload with explicit num_ctx, keep_alive, and Qwen3-safe think options.
     *
     * @param  list<array<string, mixed>>  $messages
     * @param  list<string>  $reportedCapabilities
     * @return array<string, mixed>
     */
    public function buildChatPayload(
        string $model,
        array $messages,
        bool $structuredFormat = false,
        bool $wantsReasoning = false,
        int $numCtx = self::DEFAULT_NUM_CTX,
        string $keepAlive = self::DEFAULT_KEEP_ALIVE,
        array $reportedCapabilities = [],
    ): array {
        $estimated = self::estimateTokens($messages);
        if ($estimated >= (int) floor($numCtx * 0.90)) {
            throw new RuntimeException("Estimated prompt size ({$estimated} tokens) exceeds safe Ollama num_ctx ({$numCtx}).");
        }

        $payload = [
            'model' => $model,
            'messages' => $messages,
            'stream' => false,
            'keep_alive' => $keepAlive,
            'options' => [
                'num_ctx' => $numCtx,
            ],
            ...ThinkTagNormalizer::ollamaThinkOptions($model, $structuredFormat, $wantsReasoning, $reportedCapabilities),
        ];

        if ($structuredFormat) {
            $payload['format'] = 'json';
        }

        return $payload;
    }

    /**
     * Cached /api/tags + /api/ps health probe (20s TTL) to avoid hammering local Ollama.
     *
     * @return array{healthy: bool, models: list<string>, loaded_models: list<string>, checked_at: string}
     */
    public function health(): array
    {
        if ($this->baseUrl === '') {
            return [
                'healthy' => false,
                'models' => [],
                'loaded_models' => [],
                'checked_at' => now()->toIso8601String(),
            ];
        }

        $cacheKey = 'goodform:ollama:health:'.hash('sha256', $this->baseUrl);

        return Cache::remember($cacheKey, self::HEALTH_CACHE_TTL_SECONDS, function (): array {
            $tags = Http::connectTimeout(self::CONNECT_TIMEOUT_SECONDS)
                ->timeout(5)
                ->get($this->baseUrl.'/api/tags');

            if (! $tags->successful()) {
                return [
                    'healthy' => false,
                    'models' => [],
                    'loaded_models' => [],
                    'checked_at' => now()->toIso8601String(),
                ];
            }

            $ps = Http::connectTimeout(self::CONNECT_TIMEOUT_SECONDS)
                ->timeout(5)
                ->get($this->baseUrl.'/api/ps');

            $models = collect($tags->json('models', []))
                ->pluck('name')
                ->filter(static fn (mixed $v): bool => is_string($v) && $v !== '')
                ->values()
                ->all();

            $loaded = $ps->successful()
                ? collect($ps->json('models', []))
                    ->pluck('name')
                    ->filter(static fn (mixed $v): bool => is_string($v) && $v !== '')
                    ->values()
                    ->all()
                : [];

            return [
                'healthy' => true,
                'models' => $models,
                'loaded_models' => $loaded,
                'checked_at' => now()->toIso8601String(),
            ];
        });
    }

    /**
     * Execute a chat completion against Ollama with strict connect (3s) and read (120s) timeouts.
     *
     * @param  array<string, mixed>  $payload
     * @return array{content: string, reasoning: string|null, prompt_tokens: int, completion_tokens: int}
     */
    public function chat(array $payload): array
    {
        if ($this->baseUrl === '') {
            throw new RuntimeException('Ollama base URL is not configured.');
        }

        $response = Http::acceptJson()
            ->connectTimeout(self::CONNECT_TIMEOUT_SECONDS)
            ->timeout(self::READ_TIMEOUT_SECONDS)
            ->post($this->baseUrl.'/api/chat', $payload);

        if (! $response->successful()) {
            throw new RuntimeException('Ollama request failed with HTTP '.$response->status().'.');
        }

        $rawContent = (string) data_get($response->json(), 'message.content', '');
        $normalized = ThinkTagNormalizer::normalize($rawContent);

        return [
            'content' => $normalized['content'],
            'reasoning' => $normalized['reasoning'] ?? data_get($response->json(), 'message.thinking'),
            'prompt_tokens' => (int) data_get($response->json(), 'prompt_eval_count', 0),
            'completion_tokens' => (int) data_get($response->json(), 'eval_count', 0),
        ];
    }
}
