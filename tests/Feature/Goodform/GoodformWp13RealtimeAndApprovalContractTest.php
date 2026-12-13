<?php

declare(strict_types=1);

use App\Support\PostApproval;
use App\Support\RealtimeConfig;

it('negotiates runtime realtime transport and downgrades cli-server or placeholder keys to poll', function () {
    config([
        'broadcasting.default' => 'reverb',
        'reverb.apps.apps' => [[
            'key' => 'trypost-reverb-key',
            'options' => ['host' => '127.0.0.1', 'port' => 8080, 'scheme' => 'http'],
        ]],
    ]);

    expect(RealtimeConfig::forFrontend('fpm-fcgi')['transport'])->toBe('poll');

    config([
        'reverb.apps.apps' => [[
            'key' => 'real-production-key-xyz',
            'options' => ['host' => 'ws.goodform.local', 'port' => 443, 'scheme' => 'https'],
        ]],
    ]);

    expect(RealtimeConfig::forFrontend('cli-server')['transport'])->toBe('poll')
        ->and(RealtimeConfig::forFrontend('fpm-fcgi')['transport'])->toBe('reverb')
        ->and(RealtimeConfig::forFrontend('fpm-fcgi')['reverb']['key'])->toBe('real-production-key-xyz');
});

it('exposes the canonical digestedFields contract matching PostApproval::digest', function () {
    $contract = PostApproval::digestedFields();

    expect($contract['composition'])->toBe([
        'content',
        'platform',
        'social_account_id',
        'content_type',
        'meta',
        'media',
    ])->and($contract['excluded_meta_keys'])->toContain('channel_name');
});
