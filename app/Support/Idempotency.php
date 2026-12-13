<?php

declare(strict_types=1);

namespace App\Support;

use Closure;
use Illuminate\Contracts\Cache\LockTimeoutException;
use Illuminate\Support\Facades\Cache;
use Illuminate\Validation\ValidationException;

/**
 * Cache-backed idempotency guard for MCP tools and REST API mutations.
 * Keys are strictly scoped by workspace and operation name so tenants
 * never collide or read each other's cached responses.
 */
final class Idempotency
{
    public const int TTL_SECONDS = 86400;

    public const int LOCK_SECONDS = 30;

    /**
     * Execute `$operation` once per (workspace, scope, key) and replay the
     * stored payload for identical retries within 24 hours.
     *
     * @param  array<string, mixed>  $fingerprintPayload
     * @param  Closure(): array<string, mixed>  $operation
     * @return array{replayed: bool, payload: array<string, mixed>}
     */
    public static function run(
        string $workspaceId,
        string $scope,
        ?string $key,
        array $fingerprintPayload,
        Closure $operation,
        int $ttlSeconds = self::TTL_SECONDS,
    ): array {
        $normalizedKey = is_string($key) ? trim($key) : '';

        if ($normalizedKey === '') {
            return [
                'replayed' => false,
                'payload' => $operation(),
            ];
        }

        if (strlen($normalizedKey) > 128) {
            throw ValidationException::withMessages([
                'idempotency_key' => 'Idempotency key must be 128 characters or fewer.',
            ]);
        }

        $cacheKey = sprintf(
            'goodform:idempotency:v1:%s:%s:%s',
            $workspaceId,
            $scope,
            hash('sha256', $normalizedKey),
        );

        $fingerprint = hash('sha256', json_encode(self::canonicalize($fingerprintPayload), JSON_THROW_ON_ERROR));

        $cached = Cache::get($cacheKey);
        if (is_array($cached) && isset($cached['fingerprint'], $cached['payload']) && is_array($cached['payload'])) {
            self::assertSameFingerprint($cached['fingerprint'], $fingerprint);

            return [
                'replayed' => true,
                'payload' => $cached['payload'],
            ];
        }

        try {
            return Cache::lock($cacheKey.':lock', self::LOCK_SECONDS)->block(10, function () use (
                $cacheKey,
                $fingerprint,
                $operation,
                $ttlSeconds,
            ): array {
                $existing = Cache::get($cacheKey);
                if (is_array($existing) && isset($existing['fingerprint'], $existing['payload']) && is_array($existing['payload'])) {
                    self::assertSameFingerprint($existing['fingerprint'], $fingerprint);

                    return [
                        'replayed' => true,
                        'payload' => $existing['payload'],
                    ];
                }

                $payload = $operation();

                Cache::put($cacheKey, [
                    'fingerprint' => $fingerprint,
                    'payload' => $payload,
                ], $ttlSeconds);

                return [
                    'replayed' => false,
                    'payload' => $payload,
                ];
            });
        } catch (LockTimeoutException) {
            throw ValidationException::withMessages([
                'idempotency_key' => 'A matching request with this idempotency key is still in progress. Retry shortly.',
            ]);
        }
    }

    private static function assertSameFingerprint(string $stored, string $incoming): void
    {
        if (! hash_equals($stored, $incoming)) {
            throw ValidationException::withMessages([
                'idempotency_key' => 'This idempotency key was already used with a different request payload.',
            ]);
        }
    }

    /**
     * @param  array<mixed>  $value
     * @return array<mixed>
     */
    private static function canonicalize(array $value): array
    {
        if (! array_is_list($value)) {
            ksort($value);
        }

        foreach ($value as $k => $item) {
            if (is_array($item)) {
                $value[$k] = self::canonicalize($item);
            }
        }

        return $value;
    }
}
