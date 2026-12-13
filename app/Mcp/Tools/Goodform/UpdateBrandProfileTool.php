<?php

declare(strict_types=1);

namespace App\Mcp\Tools\Goodform;

use App\Actions\Goodform\BrandProfile;
use App\Mcp\Concerns\AuthorizesMcpTool;
use App\Models\Workspace;
use App\Support\Idempotency;
use Illuminate\Contracts\JsonSchema\JsonSchema;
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
#[Description('Update or clear the workspace Goodform brand profile Markdown (UTF-8, up to 24 KB). Supports idempotency_key for safe retries.')]
class UpdateBrandProfileTool extends Tool
{
    use AuthorizesMcpTool;

    public function handle(Request $request): Response|ResponseFactory
    {
        $workspace = $this->authorizeCurrentWorkspace($request, 'update');

        if (! $workspace instanceof Workspace) {
            return $workspace;
        }

        $validated = $request->validate([
            'brand_markdown' => ['nullable', 'required_unless:clear,true', 'string', 'max:24576'],
            'clear' => ['sometimes', 'boolean'],
            'idempotency_key' => ['nullable', 'string', 'max:128'],
        ]);

        $clear = (bool) ($validated['clear'] ?? false);

        $result = Idempotency::run(
            $workspace->id,
            'mcp:goodform:brand-profile:update',
            $validated['idempotency_key'] ?? null,
            [
                'clear' => $clear,
                'brand_markdown' => $clear ? null : ($validated['brand_markdown'] ?? null),
            ],
            fn (): array => $clear
                ? BrandProfile::clear($workspace)
                : BrandProfile::update($workspace, (string) $validated['brand_markdown']),
        );

        return Response::structured([
            ...$result['payload'],
            'idempotency_replayed' => $result['replayed'],
        ]);
    }

    public function schema(JsonSchema $schema): array
    {
        return [
            'brand_markdown' => $schema->string()->description('UTF-8 Markdown brand profile (up to 24 KB). Required unless clear is true.'),
            'clear' => $schema->boolean()->description('Set to true to clear the stored brand profile.'),
            'idempotency_key' => $schema->string()->description('Optional idempotency key (up to 128 chars) to safely retry this write.'),
        ];
    }
}
