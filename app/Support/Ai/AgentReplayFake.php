<?php

declare(strict_types=1);

namespace App\Support\Ai;

use RuntimeException;

/**
 * Deterministic PR CI replay harness keyed by (model, prompt_hash, tool_schema_hash).
 * Guarantees zero live LLM calls and zero flakiness in CI evals.
 */
final class AgentReplayFake
{
    /** @var array<string, array<string, mixed>> */
    private array $fixtures = [];

    /** @var array<string, int> */
    private array $hits = [];

    public static function key(string $model, string $prompt, array $toolSchema = []): string
    {
        $promptHash = hash('sha256', $prompt);
        $schemaHash = hash('sha256', json_encode($toolSchema, JSON_THROW_ON_ERROR));

        return hash('sha256', "{$model}|{$promptHash}|{$schemaHash}");
    }

    /**
     * @param  array<string, mixed>  $toolSchema
     * @param  array<string, mixed>  $response
     */
    public function record(string $model, string $prompt, array $toolSchema, array $response): self
    {
        $key = self::key($model, $prompt, $toolSchema);
        $this->fixtures[$key] = $response;

        return $this;
    }

    /**
     * @param  array<string, mixed>  $toolSchema
     * @return array<string, mixed>
     */
    public function replay(string $model, string $prompt, array $toolSchema = []): array
    {
        $key = self::key($model, $prompt, $toolSchema);

        if (! array_key_exists($key, $this->fixtures)) {
            throw new RuntimeException("AgentReplayFake miss for model [{$model}] and key [{$key}].");
        }

        $this->hits[$key] = ($this->hits[$key] ?? 0) + 1;

        return $this->fixtures[$key];
    }

    public function hitCount(string $model, string $prompt, array $toolSchema = []): int
    {
        return $this->hits[self::key($model, $prompt, $toolSchema)] ?? 0;
    }
}
