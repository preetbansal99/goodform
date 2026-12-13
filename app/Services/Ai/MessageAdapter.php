<?php

declare(strict_types=1);

namespace App\Services\Ai;

use Illuminate\Support\Str;

/**
 * Adapts canonical conversation messages to provider-specific wire constraints:
 * - Mistral: deterministic 9-character alphanumeric tool_call_id remapping.
 * - Anthropic / Gemini: strict user/assistant turn alternation and grouped tool blocks.
 */
final class MessageAdapter
{
    /**
     * @param  list<array{role: string, content: string, tool_call_id?: string|null, tool_calls?: list<array<string, mixed>>}>  $messages
     * @return list<array<string, mixed>>
     */
    public static function adapt(string $provider, array $messages): array
    {
        return match (Str::lower(trim($provider))) {
            'mistral' => self::adaptMistral($messages),
            'anthropic', 'gemini' => self::adaptAlternatingTurns($messages),
            default => $messages,
        };
    }

    /**
     * Deterministic 9-character alphanumeric tool_call_id for Mistral compatibility.
     */
    public static function mistralToolCallId(string $originalId): string
    {
        $alnum = preg_replace('/[^a-zA-Z0-9]/', '', $originalId) ?? '';
        if (strlen($alnum) === 9) {
            return $alnum;
        }

        return substr(hash('sha256', $originalId), 0, 9);
    }

    /**
     * @param  list<array<string, mixed>>  $messages
     * @return list<array<string, mixed>>
     */
    private static function adaptMistral(array $messages): array
    {
        $adapted = [];

        foreach ($messages as $message) {
            $copy = $message;

            if (isset($copy['tool_call_id']) && is_string($copy['tool_call_id']) && $copy['tool_call_id'] !== '') {
                $copy['tool_call_id'] = self::mistralToolCallId($copy['tool_call_id']);
            }

            if (isset($copy['tool_calls']) && is_array($copy['tool_calls'])) {
                $copy['tool_calls'] = array_map(static function (array $call): array {
                    if (isset($call['id']) && is_string($call['id']) && $call['id'] !== '') {
                        $call['id'] = self::mistralToolCallId($call['id']);
                    }

                    return $call;
                }, $copy['tool_calls']);
            }

            $adapted[] = $copy;
        }

        return $adapted;
    }

    /**
     * Merge consecutive messages with the same role and group consecutive tool results
     * under a single user turn for Anthropic/Gemini strict turn alternation.
     *
     * @param  list<array<string, mixed>>  $messages
     * @return list<array<string, mixed>>
     */
    private static function adaptAlternatingTurns(array $messages): array
    {
        $result = [];

        foreach ($messages as $message) {
            $role = (string) ($message['role'] ?? 'user');

            if ($role === 'tool') {
                $block = [
                    'type' => 'tool_result',
                    'tool_use_id' => $message['tool_call_id'] ?? null,
                    'content' => (string) ($message['content'] ?? ''),
                ];

                $lastIndex = count($result) - 1;
                if ($lastIndex >= 0 && ($result[$lastIndex]['role'] ?? null) === 'user' && is_array($result[$lastIndex]['content'] ?? null)) {
                    $result[$lastIndex]['content'][] = $block;
                } else {
                    $result[] = [
                        'role' => 'user',
                        'content' => [$block],
                    ];
                }

                continue;
            }

            $lastIndex = count($result) - 1;
            if ($lastIndex >= 0 && ($result[$lastIndex]['role'] ?? null) === $role && is_string($result[$lastIndex]['content'] ?? null)) {
                $result[$lastIndex]['content'] = trim($result[$lastIndex]['content']."\n\n".(string) ($message['content'] ?? ''));

                continue;
            }

            $result[] = $message;
        }

        return $result;
    }
}
