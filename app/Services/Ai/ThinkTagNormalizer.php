<?php

declare(strict_types=1);

namespace App\Services\Ai;

use App\Exceptions\Ai\TruncatedReasoningException;
use Illuminate\Support\Str;

/**
 * Normalizes <think>...</think> reasoning blocks from local/reasoning models
 * and avoids the Qwen 3.5 `think: false` + structured `format` grammar bug.
 */
final class ThinkTagNormalizer
{
    /**
     * Extract reasoning blocks from a completed response string.
     *
     * @return array{content: string, reasoning: string|null}
     *
     * @throws TruncatedReasoningException
     */
    public static function normalize(string $raw): array
    {
        $openPos = stripos($raw, '<think>');
        if ($openPos === false) {
            return [
                'content' => trim($raw),
                'reasoning' => null,
            ];
        }

        $reasoningParts = [];
        $content = '';
        $cursor = 0;
        $length = strlen($raw);

        while ($cursor < $length) {
            $start = stripos($raw, '<think>', $cursor);
            if ($start === false) {
                $content .= substr($raw, $cursor);
                break;
            }

            $content .= substr($raw, $cursor, $start - $cursor);
            $innerStart = $start + 7;
            $end = stripos($raw, '</think>', $innerStart);

            if ($end === false) {
                throw new TruncatedReasoningException;
            }

            $reasoningParts[] = trim(substr($raw, $innerStart, $end - $innerStart));
            $cursor = $end + 8;
        }

        $reasoning = implode("\n\n", array_filter($reasoningParts, static fn (string $part): bool => $part !== ''));

        return [
            'content' => trim($content),
            'reasoning' => $reasoning !== '' ? $reasoning : null,
        ];
    }

    /**
     * Build safe Ollama thinking options. For Qwen3/Qwen3.5 models when structured
     * JSON `format` is requested, avoid `think: false` (which triggers grammar bugs)
     * and prefer `think: "low"` unless an `-instruct` tag is used.
     *
     * @param  list<string>  $reportedCapabilities
     * @return array<string, mixed>
     */
    public static function ollamaThinkOptions(
        string $model,
        bool $structuredFormat,
        bool $wantsReasoning,
        array $reportedCapabilities = [],
    ): array {
        $lower = Str::lower($model);
        $supportsThinking = in_array('thinking', $reportedCapabilities, true)
            || (str_contains($lower, 'qwen3') && ! str_contains($lower, '-instruct'))
            || str_contains($lower, 'deepseek-r1');

        if (! $supportsThinking) {
            return [];
        }

        if ($wantsReasoning) {
            return ['think' => true];
        }

        if ($structuredFormat && str_contains($lower, 'qwen3')) {
            return ['think' => 'low'];
        }

        return ['think' => false];
    }
}
