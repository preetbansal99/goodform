<?php

declare(strict_types=1);

namespace App\Mcp\Resources\Goodform;

use App\Actions\Analytics\BuildGoodformLearning;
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

#[Name('goodform-learning-prospective-memory')]
#[Uri('workspace://goodform/learning/prospective-memory')]
#[MimeType('application/json')]
#[Description('Workspace prospective learning experiments (pre-publish hypotheses and baselines) from the Goodform Learning Journal.')]
class LearningMemoryResource extends Resource
{
    use AuthorizesMcpTool;

    public function handle(Request $request, BuildGoodformLearning $learning): Response|ResponseFactory
    {
        $workspace = $this->authorizeCurrentWorkspace($request, 'view');

        if (! $workspace instanceof Workspace) {
            return $workspace;
        }

        $prospective = collect($learning->report($workspace))
            ->filter(fn (array $item): bool => ! (bool) ($item['retrospective'] ?? false))
            ->take(25)
            ->values()
            ->all();

        return Response::json([
            'workspace_id' => $workspace->id,
            'count' => count($prospective),
            'experiments' => $prospective,
        ]);
    }
}
