<?php

declare(strict_types=1);

namespace App\AgentNative;

use App\Support\TraceSanitizer;
use JsonException;
use RuntimeException;

final class PrivacyRedactor
{
    /**
     * @param  array<string, mixed>  $output
     * @return array<string, mixed>
     */
    public static function forDurableHistory(
        array $output,
        ActionPrivacy $privacy,
        string $actionName,
    ): array {
        if (! $privacy->persistInChatHistory) {
            return [
                'redacted' => true,
                'action' => $actionName,
                'reason' => 'persist_in_chat_history_disabled',
            ];
        }

        return TraceSanitizer::sanitizeArray($output);
    }

    /**
     * @param  array<string, mixed>  $arguments
     *
     * @throws JsonException
     */
    public static function issueOpaqueApprovalId(
        string $workspaceId,
        string $actionName,
        array $arguments,
    ): string {
        $key = self::signingKey();
        $canonicalArguments = self::canonicalize($arguments);

        $payload = json_encode([
            'workspace_id' => $workspaceId,
            'action' => $actionName,
            'arguments' => $canonicalArguments,
        ], JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);

        return hash_hmac('sha256', $payload, $key);
    }

    /**
     * @param  array<string, mixed>  $arguments
     */
    public static function verifyOpaqueApprovalId(
        string $approvalId,
        string $workspaceId,
        string $actionName,
        array $arguments,
    ): bool {
        if ($approvalId === '') {
            return false;
        }

        try {
            $expected = self::issueOpaqueApprovalId($workspaceId, $actionName, $arguments);
        } catch (JsonException|RuntimeException) {
            return false;
        }

        return hash_equals($expected, $approvalId);
    }

    /**
     * @param  array<array-key, mixed>  $value
     * @return array<array-key, mixed>
     */
    private static function canonicalize(array $value): array
    {
        if (array_is_list($value)) {
            return array_map(
                static fn (mixed $item): mixed => is_array($item) ? self::canonicalize($item) : $item,
                $value,
            );
        }

        ksort($value);

        foreach ($value as $k => $v) {
            if (is_array($v)) {
                $value[$k] = self::canonicalize($v);
            }
        }

        return $value;
    }

    private static function signingKey(): string
    {
        $rawKey = (string) config('app.key', '');

        if ($rawKey === '') {
            throw new RuntimeException('Application key is not configured.');
        }

        if (str_starts_with($rawKey, 'base64:')) {
            $decoded = base64_decode(substr($rawKey, 7), true);

            if ($decoded === false || $decoded === '') {
                throw new RuntimeException('Application key base64 decoding failed.');
            }

            return $decoded;
        }

        return $rawKey;
    }
}
