<?php

declare(strict_types=1);

namespace App\Mcp\Tools\Goodform;

use App\Actions\Analytics\BuildGoodformLearning;
use App\Mcp\Concerns\AuthorizesMcpTool;
use App\Models\GoodformExperiment;
use App\Models\GoodformObservation;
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
#[Description('Read the workspace Goodform Learning Journal experiments, valid factors, metrics, and observation windows. Set prospective_only to true to focus on pre-publish hypotheses.')]
class GetLearningJournalTool extends Tool
{
    use AuthorizesMcpTool;

    public function handle(Request $request, BuildGoodformLearning $learning): Response|ResponseFactory
    {
        $workspace = $this->authorizeCurrentWorkspace($request, 'view');

        if (! $workspace instanceof Workspace) {
            return $workspace;
        }

        $validated = $request->validate([
            'prospective_only' => ['sometimes', 'boolean'],
            'limit' => ['sometimes', 'integer', 'min:1', 'max:50'],
        ]);

        $experiments = collect($learning->report($workspace));

        if ((bool) ($validated['prospective_only'] ?? false)) {
            $experiments = $experiments->filter(fn (array $item): bool => ! (bool) ($item['retrospective'] ?? false));
        }

        $limit = (int) ($validated['limit'] ?? 25);

        return Response::structured([
            'experiments' => $experiments->take($limit)->values()->all(),
            'total' => $experiments->count(),
            'factors' => GoodformExperiment::FACTORS,
            'metrics' => GoodformExperiment::METRICS,
            'windows' => GoodformObservation::WINDOWS,
        ]);
    }

    public function schema(JsonSchema $schema): array
    {
        return [
            'prospective_only' => $schema->boolean()->description('When true, excludes retrospective experiments logged after publish.'),
            'limit' => $schema->integer()->description('Maximum experiments to return (1-50, default 25).'),
        ];
    }
}
