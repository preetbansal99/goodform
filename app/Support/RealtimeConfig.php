<?php

declare(strict_types=1);

namespace App\Support;

/**
 * Runtime realtime transport negotiation shared with Blade and Inertia.
 * Automatically downgrades to adaptive polling when running under PHP's
 * built-in cli-server or when Reverb credentials are missing/placeholder.
 */
final class RealtimeConfig
{
    public const array PLACEHOLDER_KEYS = [
        '',
        'your-reverb-key',
        'trypost-reverb-key',
        'change-me-reverb-key',
    ];

    /**
     * @return array{
     *     transport: 'reverb'|'poll',
     *     reverb: array{key: string, host: string, port: int, scheme: string}
     * }
     */
    public static function forFrontend(?string $sapi = null): array
    {
        $activeSapi = $sapi ?? PHP_SAPI;
        $isReverbDriver = config('broadcasting.default') === 'reverb';
        $reverbApp = $isReverbDriver ? (config('reverb.apps.apps.0') ?? []) : [];

        $key = is_string($reverbApp['key'] ?? null) ? trim($reverbApp['key']) : '';
        $host = trim((string) data_get($reverbApp, 'options.host', config('reverb.servers.reverb.host', '')));
        $port = (int) data_get($reverbApp, 'options.port', config('reverb.servers.reverb.port', 8080));
        $scheme = trim((string) data_get($reverbApp, 'options.scheme', 'http')) ?: 'http';

        $canUseReverb = $isReverbDriver
            && $activeSapi !== 'cli-server'
            && ! in_array($key, self::PLACEHOLDER_KEYS, true)
            && $host !== '';

        return [
            'transport' => $canUseReverb ? 'reverb' : 'poll',
            'reverb' => [
                'key' => $canUseReverb ? $key : '',
                'host' => $host,
                'port' => $port,
                'scheme' => $scheme,
            ],
        ];
    }
}
