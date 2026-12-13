<?php

declare(strict_types=1);

namespace App\Mcp\Tools\Goodform;

use App\Actions\Goodform\GoodformBrain;
use App\Actions\Goodform\PublicTrendDesk;
use App\Enums\BrainFormat;
use App\Mcp\Concerns\AuthorizesMcpTool;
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
#[Description('Prepare a grounded Goodform Brain Studio brief using workspace context, brand profile, and fresh public trends. Returns a prepared run ID and brief_hash without publishing or bypassing human review.')]
class PrepareBrainBriefTool extends Tool
{
    use AuthorizesMcpTool;

    public function handle(Request $request, PublicTrendDesk $desk): Response|ResponseFactory
    {
        $workspace = $this->authorizeCurrentWorkspace($request, 'view');

        if (! $workspace instanceof Workspace) {
            return $workspace;
        }

        $formats = array_map(static fn (BrainFormat $format): string => $format->value, BrainFormat::cases());

        $validated = $request->validate([
            'format' => ['required', 'string', Rule::in($formats)],
            'niche' => ['required', 'string', 'max:200'],
            'voice' => ['required', 'string', 'max:200'],
            'goal' => ['required', 'string', 'max:300'],
            'brief' => ['required', 'string', 'max:2000'],
            'channel_id' => ['nullable', 'uuid'],
            'source_id' => ['nullable', 'uuid'],
            'include_visual' => ['sometimes', 'boolean'],
            'include_brand_profile' => ['sometimes', 'boolean'],
            'idempotency_key' => ['nullable', 'string', 'max:128'],
        ]);

        $actor = $request->user();

        $result = Idempotency::run(
            $workspace->id,
            'mcp:goodform:brain:prepare',
            $validated['idempotency_key'] ?? null,
            collect($validated)->except('idempotency_key')->all(),
            function () use ($workspace, $actor, $validated, $desk): array {
                $run = GoodformBrain::prepare($workspace, $actor, $validated, $desk->freshEvidence());

                return [
                    'run' => [
                        'id' => $run->id,
                        'status' => $run->status->value,
                        'format' => $run->format->value,
                        'provider' => $run->provider,
                        'model' => $run->model,
                        'brief_hash' => $run->brief_hash,
                        'created_at' => $run->created_at?->toIso8601String(),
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
        $formats = array_map(static fn (BrainFormat $format): string => $format->value, BrainFormat::cases());

        return [
            'format' => $schema->string()->enum($formats)->required()->description('Target content format.'),
            'niche' => $schema->string()->required()->description('Creator niche or subject area (max 200 chars).'),
            'voice' => $schema->string()->required()->description('Desired creator voice/tone (max 200 chars).'),
            'goal' => $schema->string()->required()->description('Primary content goal (max 300 chars).'),
            'brief' => $schema->string()->required()->description('Creative prompt or angle to explore (max 2000 chars).'),
            'channel_id' => $schema->string()->description('Optional connected social channel UUID for channel-specific evidence.'),
            'source_id' => $schema->string()->description('Optional source publication UUID to anchor the brief.'),
            'include_visual' => $schema->boolean()->description('Include visual reference from source_id if available.'),
            'include_brand_profile' => $schema->boolean()->description('Include workspace brand profile Markdown (default true).'),
            'idempotency_key' => $schema->string()->description('Optional idempotency key (up to 128 chars) to safely retry this write.'),
        ];
    }
}
