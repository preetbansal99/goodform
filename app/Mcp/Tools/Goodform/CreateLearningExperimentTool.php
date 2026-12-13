<?php

declare(strict_types=1);

namespace App\Mcp\Tools\Goodform;

use App\Actions\Analytics\BuildGoodformLearning;
use App\Actions\Analytics\SyncTryPostPublication;
use App\Actions\Goodform\RecordLearningExperiment;
use App\Mcp\Concerns\AuthorizesMcpTool;
use App\Models\GoodformExperiment;
use App\Models\GoodformObservation;
use App\Models\Workspace;
use App\Support\Idempotency;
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

#[IsReadOnly(false)]
#[IsDestructive(false)]
#[IsOpenWorld(false)]
#[Description('Record a learning experiment on an approved post revision in the Goodform Learning Journal. Supports idempotency_key for safe retries.')]
class CreateLearningExperimentTool extends Tool
{
    use AuthorizesMcpTool;

    public function handle(
        Request $request,
        BuildGoodformLearning $learning,
        SyncTryPostPublication $publication,
    ): Response|ResponseFactory {
        $workspace = $this->authorizeCurrentWorkspace($request, 'createPost');

        if (! $workspace instanceof Workspace) {
            return $workspace;
        }

        $validated = $request->validate([
            'post_id' => ['required', 'uuid'],
            'review_revision' => ['required', 'integer', 'min:1'],
            'factor' => ['required', Rule::in(GoodformExperiment::FACTORS)],
            'hypothesis' => ['required', 'string', 'max:1500'],
            'metric' => ['required', Rule::in(array_keys(GoodformExperiment::METRICS))],
            'window_hours' => ['required', 'integer', Rule::in(GoodformObservation::WINDOWS)],
            'target_lift' => ['required', 'numeric', 'between:5,100'],
            'idempotency_key' => ['nullable', 'string', 'max:128'],
        ]);

        $actor = $request->user();

        $result = Idempotency::run(
            $workspace->id,
            'mcp:goodform:learning:create',
            $validated['idempotency_key'] ?? null,
            collect($validated)->except('idempotency_key')->all(),
            function () use ($workspace, $actor, $validated, $learning, $publication): array {
                $experiment = RecordLearningExperiment::execute($workspace, $actor, $validated, $learning, $publication);

                return [
                    'experiment' => [
                        'id' => $experiment->id,
                        'post_id' => $experiment->post_id,
                        'review_revision' => $experiment->review_revision,
                        'content_hash' => $experiment->content_hash,
                        'format' => $experiment->format,
                        'title' => $experiment->title,
                        'factor' => $experiment->factor,
                        'hypothesis' => $experiment->hypothesis,
                        'metric' => $experiment->metric,
                        'window_hours' => $experiment->window_hours,
                        'target_lift' => $experiment->target_lift,
                        'retrospective' => (bool) $experiment->retrospective,
                        'baseline' => $experiment->baseline,
                    ],
                ];
            },
        );

        return Response::structured([
            ...$result['payload'],
            'idempotency_replayed' => $result['replayed'],
        ]);
    }

    public function schema(JsonSchema $schema): array
    {
        return [
            'post_id' => $schema->string()->required()->description('UUID of an approved post on an analytics-capable channel.'),
            'review_revision' => $schema->integer()->required()->description('Exact review_revision of the approved post.'),
            'factor' => $schema->string()->enum(GoodformExperiment::FACTORS)->required()->description('Controlled creative factor being tested.'),
            'hypothesis' => $schema->string()->required()->description('Clear falsifiable hypothesis (max 1500 chars).'),
            'metric' => $schema->string()->enum(array_keys(GoodformExperiment::METRICS))->required()->description('Primary outcome metric.'),
            'window_hours' => $schema->integer()->enum(GoodformObservation::WINDOWS)->required()->description('Observation window in hours.'),
            'target_lift' => $schema->number()->required()->description('Expected lift percentage between 5 and 100.'),
            'idempotency_key' => $schema->string()->description('Optional idempotency key (up to 128 chars) to safely retry this write.'),
        ];
    }
}
