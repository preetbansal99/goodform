<?php

declare(strict_types=1);

use App\Enums\Agent\AgentRunStatus;
use App\Models\AgentRun;
use App\Models\User;
use App\Models\Workspace;
use App\Support\TraceSanitizer;

it('scrubs Bearer tokens, API keys, and sensitive keys from traces and agent_run_events', function () {
    $canary = 'Bearer secret_canary_123';
    $apiKeyCanary = 'sk-canary-999888777';

    $sanitized = TraceSanitizer::sanitizeArray([
        'summary' => "Request failed with {$canary} and {$apiKeyCanary}",
        'headers' => [
            'Authorization' => $canary,
            'Cookie' => 'session=secret_cookie',
        ],
        'nested' => [
            'access_token' => 'tok_live_12345',
            'safe' => 'hello',
        ],
    ]);

    $encoded = json_encode($sanitized, JSON_THROW_ON_ERROR);

    expect($encoded)
        ->not->toContain('secret_canary_123')
        ->not->toContain('sk-canary-999888777')
        ->not->toContain('secret_cookie')
        ->not->toContain('tok_live_12345')
        ->and($sanitized['nested']['safe'])->toBe('hello');

    $user = User::factory()->create();
    $workspace = Workspace::factory()->create(['user_id' => $user->id]);
    $run = AgentRun::query()->create([
        'workspace_id' => $workspace->id,
        'user_id' => $user->id,
        'agent_type' => 'trend_researcher',
        'status' => AgentRunStatus::Running,
        'goal' => 'Verify sanitizer',
    ]);

    $event = $run->appendEvent('step.debug', [
        'summary' => "Leaked {$canary}",
        'authorization' => $canary,
    ], broadcast: false);

    $stored = json_encode($event->fresh()->payload, JSON_THROW_ON_ERROR);
    $envelope = json_encode($event->fresh()->toCompactEnvelope(), JSON_THROW_ON_ERROR);

    expect($stored)->not->toContain('secret_canary_123')
        ->and($envelope)->not->toContain('secret_canary_123');
});
