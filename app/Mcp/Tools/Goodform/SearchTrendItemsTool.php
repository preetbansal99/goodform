<?php

declare(strict_types=1);

namespace App\Mcp\Tools\Goodform;

use App\Actions\Goodform\PublicTrendDesk;
use App\Actions\Goodform\QueryPublicTrends;
use App\Mcp\Concerns\AuthorizesMcpTool;
use App\Models\Workspace;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use Illuminate\Validation\Rule;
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
#[Description('Search and paginate cached public trend items from the Goodform Trend Desk with health status and source diagnostics. Defaults to 10 summary items per page (max 25).')]
class SearchTrendItemsTool extends Tool
{
    use AuthorizesMcpTool;

    public function handle(Request $request, PublicTrendDesk $desk): Response|ResponseFactory
    {
        $workspace = $this->authorizeCurrentWorkspace($request, 'view');

        if (! $workspace instanceof Workspace) {
            return $workspace;
        }

        $validated = $request->validate([
            'source' => ['nullable', 'string', 'max:50'],
            'query' => ['nullable', 'string', 'max:120'],
            'limit' => ['sometimes', 'integer', 'min:1', 'max:'.QueryPublicTrends::MAX_LIMIT],
            'cursor' => ['nullable', 'string', 'max:64'],
            'verbosity' => ['sometimes', 'string', Rule::in(['summary', 'full'])],
        ]);

        return Response::structured(QueryPublicTrends::execute($desk, $validated));
    }

    public function schema(JsonSchema $schema): array
    {
        return [
            'source' => $schema->string()->description('Optional source key filter (e.g. youtube, reddit, x).'),
            'query' => $schema->string()->description('Optional case-insensitive substring filter over title, category, or platform.'),
            'limit' => $schema->integer()->description('Items per page (1-25, default 10).'),
            'cursor' => $schema->string()->description('Opaque next_cursor returned by a previous call.'),
            'verbosity' => $schema->string()->enum(['summary', 'full'])->description('Use summary (default) for compact titles/links or full to include metrics.'),
        ];
    }
}
