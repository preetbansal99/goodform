<?php

declare(strict_types=1);

namespace App\Console\Commands\AgentNative;

use App\AgentNative\ActionRegistry;
use Illuminate\Console\Command;

final class ListActionsCommand extends Command
{
    protected $signature = 'agent-native:list {--json : Output catalog as JSON}';

    protected $description = 'List all registered Agent-Native Shared Actions available across UI, HTTP, MCP, A2A, and CLI.';

    public function handle(ActionRegistry $registry): int
    {
        $catalog = $registry->toCatalog();

        if ((bool) $this->option('json')) {
            $this->line((string) json_encode($catalog, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES));

            return self::SUCCESS;
        }

        if ($catalog === []) {
            $this->warn('No agent-native actions are currently registered.');

            return self::SUCCESS;
        }

        $rows = array_map(static function (array $item): array {
            $privacy = $item['privacy'];
            $flags = sprintf(
                'history:%s browser:%s review:%s',
                $privacy['persistInChatHistory'] ? 'yes' : 'no',
                $privacy['persistInBrowser'] ? 'yes' : 'no',
                $privacy['requiresHumanReview'] ? 'yes' : 'no',
            );

            return [
                $item['name'],
                $item['httpMethod'],
                $item['ability'],
                $flags,
                $item['description'],
            ];
        }, $catalog);

        $this->table(['Action', 'HTTP', 'Ability', 'Privacy', 'Description'], $rows);

        return self::SUCCESS;
    }
}
