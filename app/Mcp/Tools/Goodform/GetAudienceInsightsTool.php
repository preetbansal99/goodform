<?php

declare(strict_types=1);

namespace App\Mcp\Tools\Goodform;

use App\Actions\Goodform\BuildInstagramAudience;
use App\Mcp\Concerns\AuthorizesMcpTool;
use App\Models\SocialAccount;
use App\Models\Workspace;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use Laravel\Mcp\Request;
use Laravel\Mcp\Response;
use Laravel\Mcp\ResponseFactory;
use Laravel\Mcp\Server\Attributes\Description;
use Laravel\Mcp\Server\Tool;
use Laravel\Mcp\Server\Tools\Annotations\IsDestructive;
use Laravel\Mcp\Server\Tools\Annotations\IsOpenWorld;
use Laravel\Mcp\Server\Tools\Annotations\IsReadOnly;

#[IsReadOnly(true)]
#[IsDestructive(false)]
#[IsOpenWorld(false)]
#[Description('Read Goodform Instagram audience insights summary, connected Instagram channels, and saved creator references for the current workspace.')]
class GetAudienceInsightsTool extends Tool
{
    use AuthorizesMcpTool;

    public function handle(Request $request): Response|ResponseFactory
    {
        $workspace = $this->authorizeCurrentWorkspace($request, 'view');

        if (! $workspace instanceof Workspace) {
            return $workspace;
        }

        $validated = $request->validate([
            'channel_id' => ['nullable', 'uuid'],
        ]);

        $channels = BuildInstagramAudience::channels($workspace)->get();

        if (filled($validated['channel_id'] ?? null)) {
            $selected = $channels->firstWhere('id', $validated['channel_id']);
            if (! $selected instanceof SocialAccount) {
                return Response::error('Instagram channel not found in this workspace.');
            }
        } else {
            $selected = $channels->first();
        }

        return Response::structured([
            'channels' => $channels->map(fn (SocialAccount $channel): array => [
                'id' => $channel->id,
                'label' => $channel->handle_label ?: $channel->display_label,
            ])->values()->all(),
            'selected_channel_id' => $selected?->id,
            'audience' => $selected ? BuildInstagramAudience::summary($workspace, $selected) : null,
            'references' => $selected
                ? BuildInstagramAudience::references($workspace, $selected)
                    ->latest('updated_at')
                    ->orderBy('id')
                    ->get(['id', 'kind', 'label', 'note'])
                    ->toArray()
                : [],
        ]);
    }

    public function schema(JsonSchema $schema): array
    {
        return [
            'channel_id' => $schema->string()->description('Optional connected Instagram channel UUID. Defaults to the first connected Instagram channel.'),
        ];
    }
}
