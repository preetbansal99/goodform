<?php

declare(strict_types=1);

namespace App\Console\Commands\AgentNative;

use App\AgentNative\ActionContext;
use App\AgentNative\ActionRegistry;
use App\AgentNative\ApplicationStateStore;
use App\Models\User;
use App\Models\Workspace;
use Illuminate\Console\Command;
use Throwable;

final class RunActionCommand extends Command
{
    protected $signature = 'agent-native:run
        {action : Registered action name}
        {--workspace= : Workspace UUID}
        {--user= : User UUID}
        {--input={} : JSON object of action arguments}
        {--idempotency-key= : Optional idempotency key}';

    protected $description = 'Execute a registered Agent-Native Shared Action from the CLI surface.';

    public function handle(ActionRegistry $registry, ApplicationStateStore $stateStore): int
    {
        $actionName = (string) $this->argument('action');
        if ($registry->get($actionName) === null) {
            $this->error("Unknown agent-native action [{$actionName}]. Run `php artisan agent-native:list` to inspect available actions.");

            return self::FAILURE;
        }

        $workspaceId = $this->option('workspace');
        $userId = $this->option('user');

        $workspace = is_string($workspaceId) && $workspaceId !== ''
            ? Workspace::query()->find($workspaceId)
            : null;
        if (! $workspace instanceof Workspace) {
            $this->error('Valid --workspace UUID is required.');

            return self::FAILURE;
        }

        $user = is_string($userId) && $userId !== ''
            ? User::query()->find($userId)
            : null;
        if (! $user instanceof User) {
            $this->error('Valid --user UUID is required.');

            return self::FAILURE;
        }

        $rawInput = (string) ($this->option('input') ?: '{}');
        $decoded = json_decode($rawInput, true);
        if (! is_array($decoded)) {
            $this->error('The --input option must be a valid JSON object.');

            return self::FAILURE;
        }

        $idempotencyKey = $this->option('idempotency-key');

        try {
            $context = new ActionContext(
                workspace: $workspace,
                user: $user,
                surface: 'cli',
                idempotencyKey: is_string($idempotencyKey) && $idempotencyKey !== '' ? $idempotencyKey : null,
                applicationState: $stateStore->snapshot($workspace, $user),
            );

            $result = $registry->execute($actionName, $decoded, $context);
        } catch (Throwable $exception) {
            $this->error($exception->getMessage());

            return self::FAILURE;
        }

        $this->line((string) json_encode([
            'action' => $actionName,
            'surface' => 'cli',
            'data' => $result,
        ], JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES));

        return self::SUCCESS;
    }
}
