<?php

declare(strict_types=1);

namespace App\Support;

/**
 * Scrubs Bearer tokens, API keys, cookies, and secret fields before persisting
 * agent step traces, agent run events, or diagnostic logs.
 */
final class TraceSanitizer
{
    public const string REDACTED = '[REDACTED]';

    private const array SENSITIVE_KEYS = [
        'authorization',
        'cookie',
        'set-cookie',
        'access_token',
        'refresh_token',
        'api_key',
        'apikey',
        'signing_secret',
        'client_secret',
        'password',
        'secret',
        'token',
    ];

    private const array SECRET_PATTERNS = [
        '/\bBearer\s+[A-Za-z0-9._~+\/-]+=*/i',
        '/\bsk-[A-Za-z0-9_-]{8,}\b/',
        '/\bghp_[A-Za-z0-9]{12,}\b/',
        '/\bxox[baprs]-[A-Za-z0-9-]{10,}\b/',
    ];

    public static function sanitizeString(string $value): string
    {
        $sanitized = $value;
        foreach (self::SECRET_PATTERNS as $pattern) {
            $sanitized = (string) preg_replace($pattern, self::REDACTED, $sanitized);
        }

        return $sanitized;
    }

    /**
     * @param  array<mixed>  $payload
     * @return array<mixed>
     */
    public static function sanitizeArray(array $payload): array
    {
        $clean = [];

        foreach ($payload as $key => $value) {
            if (is_string($key) && self::isSensitiveKey($key)) {
                $clean[$key] = self::REDACTED;

                continue;
            }

            if (is_array($value)) {
                $clean[$key] = self::sanitizeArray($value);
            } elseif (is_string($value)) {
                $clean[$key] = self::sanitizeString($value);
            } else {
                $clean[$key] = $value;
            }
        }

        return $clean;
    }

    private static function isSensitiveKey(string $key): bool
    {
        $normalized = strtolower(trim($key));
        foreach (self::SENSITIVE_KEYS as $needle) {
            if ($normalized === $needle || str_ends_with($normalized, '_'.$needle)) {
                return true;
            }
        }

        return false;
    }
}
