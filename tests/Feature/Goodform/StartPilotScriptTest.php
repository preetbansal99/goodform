<?php

declare(strict_types=1);

use App\Enums\SocialAccount\Platform;
use Illuminate\Support\Facades\File;
use Symfony\Component\Process\Process;

function runStartPilotBash(string $bashCommand, array $env = []): Process
{
    $process = new Process(['/bin/bash', '-c', $bashCommand], base_path(), $env);
    $process->run();

    return $process;
}

function makeIsolatedTempDir(): string
{
    $dir = sys_get_temp_dir().'/goodform-pilot-test-'.bin2hex(random_bytes(8));
    mkdir($dir, 0700, true);

    return $dir;
}

test('start-pilot.sh passes macOS bash syntax check', function () {
    $process = new Process(['/bin/bash', '-n', base_path('desktop/macos/start-pilot.sh')], base_path());
    $process->run();

    expect($process->getExitCode())->toBe(0, $process->getErrorOutput());
});

test('start-pilot.sh resolves the Horizon queues for the standard worker and leaves agents to their dedicated worker', function () {
    $scriptPath = base_path('desktop/macos/start-pilot.sh');
    $phpBin = PHP_BINARY;
    $projectDir = base_path();

    $process = runStartPilotBash(<<<'BASH'
set -euo pipefail
source "$START_PILOT_SCRIPT"
project_dir="$TEST_PROJECT_DIR"
php_bin="$TEST_PHP_BIN"
pilot_env=()
resolve_queue_list
BASH, [
        'START_PILOT_SCRIPT' => $scriptPath,
        'TEST_PROJECT_DIR' => $projectDir,
        'TEST_PHP_BIN' => $phpBin,
    ]);

    expect($process->getExitCode())->toBe(0, $process->getErrorOutput());

    $resolvedQueues = array_values(array_filter(explode(',', trim($process->getOutput()))));

    $expectedQueues = [];
    foreach (config('horizon.defaults', []) as $supervisor) {
        foreach (($supervisor['queue'] ?? []) as $queue) {
            if (is_string($queue) && $queue !== '' && $queue !== 'agents' && ! in_array($queue, $expectedQueues, true)) {
                $expectedQueues[] = $queue;
            }
        }
    }

    expect($resolvedQueues)->toBe($expectedQueues)
        ->and($resolvedQueues)->toContain('default', 'posthog', 'broadcasts', 'webhooks', 'analytics', 'media-imports', 'media-adoption', 'rss-feeds')
        ->and($resolvedQueues)->not->toContain('agents');

    foreach (Platform::enabledQueues() as $platformQueue) {
        expect($resolvedQueues)->toContain($platformQueue);
    }

    // Fallback path when PHP binary cannot resolve Horizon config
    $fallbackProcess = runStartPilotBash(<<<'BASH'
set -euo pipefail
source "$START_PILOT_SCRIPT"
project_dir="$TEST_PROJECT_DIR"
php_bin="/nonexistent/php"
pilot_env=()
resolve_queue_list
BASH, [
        'START_PILOT_SCRIPT' => $scriptPath,
        'TEST_PROJECT_DIR' => $projectDir,
    ]);

    expect($fallbackProcess->getExitCode())->toBe(0, $fallbackProcess->getErrorOutput());
    $fallbackQueues = array_values(array_filter(explode(',', trim($fallbackProcess->getOutput()))));
    expect($fallbackQueues)->toContain('default', 'posthog', 'broadcasts', 'webhooks', 'media-adoption', 'rss-feeds');
});

test('start-pilot.sh provisions Reverb env vars, configures pilot_env, and starts reverb:start on 127.0.0.1:8080', function () {
    $scriptPath = base_path('desktop/macos/start-pilot.sh');
    $scriptContents = File::get($scriptPath);

    expect($scriptContents)
        ->toContain('start_service queue queue:work database --queue="$queue_list" --sleep=3')
        ->toContain('start_service reverb reverb:start --host=127.0.0.1 --port=8080');

    $tempDir = makeIsolatedTempDir();

    try {
        $envPath = $tempDir.'/.env';
        file_put_contents($envPath, implode("\n", [
            'APP_NAME=Goodform',
            'FILESYSTEM_DISK=local',
            'REVERB_APP_ID=',
            'REVERB_APP_KEY=your-reverb-key',
            'REVERB_APP_SECRET=your-reverb-secret',
            '',
        ]));
        chmod($envPath, 0644);

        $process = runStartPilotBash(<<<'BASH'
set -euo pipefail
source "$START_PILOT_SCRIPT"
project_dir="$TEST_PROJECT_DIR"
brew_prefix="/opt/homebrew"
socket_dir="/tmp"
pg_port=55436
init_pilot_env
printf '%s\n' "${pilot_env[@]}"
BASH, [
            'START_PILOT_SCRIPT' => $scriptPath,
            'TEST_PROJECT_DIR' => $tempDir,
        ]);

        expect($process->getExitCode())->toBe(0, $process->getErrorOutput());

        $emitted = explode("\n", trim($process->getOutput()));
        expect($emitted)->toContain(
            'BROADCAST_CONNECTION=reverb',
            'REVERB_HOST=127.0.0.1',
            'REVERB_PORT=8080',
            'REVERB_SCHEME=http',
            'REVERB_APP_ID=1001',
        );

        $parsed = [];
        foreach ($emitted as $entry) {
            if (str_contains($entry, '=')) {
                [$k, $v] = explode('=', $entry, 2);
                $parsed[$k] = $v;
            }
        }

        expect($parsed['REVERB_APP_KEY'] ?? '')->toMatch('/^[0-9a-f]{32}$/')
            ->and($parsed['REVERB_APP_SECRET'] ?? '')->toMatch('/^[0-9a-f]{32}$/')
            ->and($parsed['REVERB_APP_KEY'])->not->toBe($parsed['REVERB_APP_SECRET']);
    } finally {
        File::deleteDirectory($tempDir);
    }
});

test('start-pilot.sh safely replaces placeholder Reverb keys in isolated .env without clobbering existing valid keys', function () {
    $scriptPath = base_path('desktop/macos/start-pilot.sh');
    $tempDir = makeIsolatedTempDir();

    try {
        $envPath = $tempDir.'/.env';
        file_put_contents($envPath, implode("\n", [
            'APP_NAME="Goodform"',
            '# REVERB_APP_KEY=commented-out-value',
            'REVERB_APP_ID=',
            'REVERB_APP_KEY=your-reverb-key',
            'REVERB_APP_SECRET="your-reverb-secret"',
            'CUSTOM_SETTING=keep-intact',
            '',
        ]));
        chmod($envPath, 0644);

        $firstRun = runStartPilotBash(<<<'BASH'
set -euo pipefail
source "$START_PILOT_SCRIPT"
ensure_reverb_env "$TEST_ENV_FILE"
printf 'ID=%s\nKEY=%s\nSECRET=%s\n' "$reverb_app_id" "$reverb_app_key" "$reverb_app_secret"
BASH, [
            'START_PILOT_SCRIPT' => $scriptPath,
            'TEST_ENV_FILE' => $envPath,
        ]);

        expect($firstRun->getExitCode())->toBe(0, $firstRun->getErrorOutput());

        $updatedContents = file_get_contents($envPath);
        expect($updatedContents)
            ->toContain('APP_NAME="Goodform"')
            ->toContain('# REVERB_APP_KEY=commented-out-value')
            ->toContain('CUSTOM_SETTING=keep-intact')
            ->toContain("REVERB_APP_ID=1001\n")
            ->not->toContain('your-reverb-key')
            ->not->toContain('your-reverb-secret');

        clearstatcache(true, $envPath);
        expect(fileperms($envPath) & 0777)->toBe(0600);

        preg_match('/^REVERB_APP_KEY=([0-9a-f]{32})$/m', $updatedContents, $keyMatch);
        preg_match('/^REVERB_APP_SECRET=([0-9a-f]{32})$/m', $updatedContents, $secretMatch);
        expect($keyMatch[1] ?? null)->not->toBeNull()
            ->and($secretMatch[1] ?? null)->not->toBeNull();

        $generatedKey = $keyMatch[1];
        $generatedSecret = $secretMatch[1];

        // Re-running must preserve existing valid keys and custom REVERB_APP_ID
        $customEnvPath = $tempDir.'/.env.custom';
        file_put_contents($customEnvPath, implode("\n", [
            'REVERB_APP_ID=2048',
            "REVERB_APP_KEY={$generatedKey}",
            "REVERB_APP_SECRET={$generatedSecret}",
            '',
        ]));
        chmod($customEnvPath, 0600);

        $secondRun = runStartPilotBash(<<<'BASH'
set -euo pipefail
source "$START_PILOT_SCRIPT"
ensure_reverb_env "$TEST_ENV_FILE"
ensure_reverb_env "$TEST_CUSTOM_ENV_FILE"
BASH, [
            'START_PILOT_SCRIPT' => $scriptPath,
            'TEST_ENV_FILE' => $envPath,
            'TEST_CUSTOM_ENV_FILE' => $customEnvPath,
        ]);

        expect($secondRun->getExitCode())->toBe(0, $secondRun->getErrorOutput());
        expect(file_get_contents($envPath))->toContain("REVERB_APP_KEY={$generatedKey}\n")
            ->toContain("REVERB_APP_SECRET={$generatedSecret}\n");
        expect(file_get_contents($customEnvPath))->toBe(implode("\n", [
            'REVERB_APP_ID=2048',
            "REVERB_APP_KEY={$generatedKey}",
            "REVERB_APP_SECRET={$generatedSecret}",
            '',
        ]));
    } finally {
        File::deleteDirectory($tempDir);
    }
});
