<?php

declare(strict_types=1);

namespace App\Mcp\Tools\Goodform;

use App\Jobs\RefreshGoodformPublicTrends;
use App\Mcp\Concerns\AuthorizesMcpTool;
use App\Models\Workspace;
use Laravel\Mcp\Request;
use Laravel\Mcp\Response;
use Laravel\Mcp\ResponseFactory;
use Laravel\Mcp\Server\Attributes\Description;
use Laravel\Mcp\Server\Tool;
use Laravel\Mcp\Server\Tools\Annotations\IsDestructive;
use Laravel\Mcp\Server\Tools\Annotations\IsOpenWorld;
use Laravel\Mcp\Server\Tools\Annotations\IsReadOnly;

#[IsReadOnly(false)]
#[IsDestructive(false)]
#[IsOpenWorld(true)]
#[Description('Queue an asynchronous refresh of the Goodform Public Trend Desk snapshot. Returns immediately with status queued; deduplicated across concurrent callers.')]
class RefreshTrendsTool extends Tool
{
    use AuthorizesMcpTool;

    public function handle(Request $request): Response|ResponseFactory
    {
        $workspace = $this->authorizeCurrentWorkspace($request, 'view');

        if (! $workspace instanceof Workspace) {
            return $workspace;
        }

        RefreshGoodformPublicTrends::dispatch();

        return Response::structured([
            'status' => 'queued',
            'message' => 'Trend desk refresh queued asynchronously. Read search-trend-items-tool or workspace://goodform/trends/latest shortly for updated signals.',
        ]);
    }
}
