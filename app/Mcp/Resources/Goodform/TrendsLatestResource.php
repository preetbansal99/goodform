<?php

declare(strict_types=1);

namespace App\Mcp\Resources\Goodform;

use App\Actions\Goodform\PublicTrendDesk;
use App\Actions\Goodform\QueryPublicTrends;
use App\Mcp\Concerns\AuthorizesMcpTool;
use App\Models\Workspace;
use Laravel\Mcp\Request;
use Laravel\Mcp\Response;
use Laravel\Mcp\ResponseFactory;
use Laravel\Mcp\Server\Attributes\Description;
use Laravel\Mcp\Server\Attributes\MimeType;
use Laravel\Mcp\Server\Attributes\Name;
use Laravel\Mcp\Server\Attributes\Uri;
use Laravel\Mcp\Server\Resource;

#[Name('goodform-trends-latest')]
#[Uri('workspace://goodform/trends/latest')]
#[MimeType('application/json')]
#[Description('Latest cached Goodform Public Trend Desk summary (top 15 items) with source health diagnostics.')]
class TrendsLatestResource extends Resource
{
    use AuthorizesMcpTool;

    public function handle(Request $request, PublicTrendDesk $desk): Response|ResponseFactory
    {
        $workspace = $this->authorizeCurrentWorkspace($request, 'view');

        if (! $workspace instanceof Workspace) {
            return $workspace;
        }

        $snapshot = QueryPublicTrends::execute($desk, [
            'limit' => 15,
            'verbosity' => 'summary',
        ]);

        return Response::json($snapshot);
    }
}
