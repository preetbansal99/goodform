<?php

declare(strict_types=1);

namespace App\Services\Ai;

use App\Exceptions\Ai\UnsupportedCapabilityException;
use Illuminate\Support\Str;

final readonly class ModelCapabilities
{
    public function __construct(
        public string $provider,
        public string $model,
        public bool $vision = false,
        public bool $tools = true,
        public bool $structuredOutput = true,
        public bool $streamingWithTools = true,
        public bool $reasoning = false,
        public int $contextWindow = 32768,
    ) {}

    public static function for(string $provider, string $model): self
    {
        $normalizedProvider = Str::lower(trim($provider));
        $normalizedModel = Str::lower(trim($model));

        if ($normalizedProvider === 'ollama' || $normalizedProvider === 'openai-compatible') {
            $isVision = str_contains($normalizedModel, 'vl')
                || str_contains($normalizedModel, 'vision')
                || str_contains($normalizedModel, 'llava')
                || str_contains($normalizedModel, 'gemma3');

            $isReasoning = str_contains($normalizedModel, 'deepseek-r1')
                || str_contains($normalizedModel, 'qwq')
                || (str_contains($normalizedModel, 'qwen3') && ! str_contains($normalizedModel, '-instruct'));

            return new self(
                provider: $normalizedProvider,
                model: $model,
                vision: $isVision,
                tools: ! str_contains($normalizedModel, 'deepseek-r1'),
                structuredOutput: true,
                streamingWithTools: false,
                reasoning: $isReasoning,
                contextWindow: 32768,
            );
        }

        if ($normalizedProvider === 'anthropic') {
            return new self(
                provider: $normalizedProvider,
                model: $model,
                vision: true,
                tools: true,
                structuredOutput: true,
                streamingWithTools: true,
                reasoning: str_contains($normalizedModel, 'claude-3-7') || str_contains($normalizedModel, 'claude-4') || str_contains($normalizedModel, 'sonnet-4') || str_contains($normalizedModel, 'opus-4'),
                contextWindow: 200000,
            );
        }

        if ($normalizedProvider === 'gemini') {
            return new self(
                provider: $normalizedProvider,
                model: $model,
                vision: true,
                tools: true,
                structuredOutput: true,
                streamingWithTools: true,
                reasoning: str_contains($normalizedModel, '2.5') || str_contains($normalizedModel, 'thinking'),
                contextWindow: 1000000,
            );
        }

        if ($normalizedProvider === 'mistral') {
            return new self(
                provider: $normalizedProvider,
                model: $model,
                vision: str_contains($normalizedModel, 'pixtral') || str_contains($normalizedModel, 'small-3.1'),
                tools: true,
                structuredOutput: true,
                streamingWithTools: true,
                reasoning: str_contains($normalizedModel, 'magistral'),
                contextWindow: 128000,
            );
        }

        return new self(
            provider: $normalizedProvider,
            model: $model,
            vision: ! str_contains($normalizedModel, 'o1-mini'),
            tools: true,
            structuredOutput: true,
            streamingWithTools: true,
            reasoning: str_starts_with($normalizedModel, 'o1') || str_starts_with($normalizedModel, 'o3') || str_starts_with($normalizedModel, 'o4') || str_contains($normalizedModel, 'gpt-5'),
            contextWindow: 128000,
        );
    }

    /**
     * @throws UnsupportedCapabilityException
     */
    public function assertSatisfies(CapabilityRequirement $requirement): void
    {
        $missing = [];

        if ($requirement->vision && ! $this->vision) {
            $missing[] = 'vision';
        }
        if ($requirement->tools && ! $this->tools) {
            $missing[] = 'tools';
        }
        if ($requirement->structuredOutput && ! $this->structuredOutput) {
            $missing[] = 'structured_output';
        }
        if ($requirement->streamingWithTools && ! $this->streamingWithTools) {
            $missing[] = 'streaming_with_tools';
        }
        if ($requirement->minContextTokens > 0 && $this->contextWindow < $requirement->minContextTokens) {
            $missing[] = "context_window({$requirement->minContextTokens})";
        }

        if ($missing !== []) {
            throw new UnsupportedCapabilityException($this->provider, $this->model, $missing);
        }
    }
}
