<?php

declare(strict_types=1);

namespace App\Mcp\Tools\Post;

use Illuminate\Contracts\JsonSchema\JsonSchema;
use Laravel\Mcp\Request;
use Laravel\Mcp\Response;
use Laravel\Mcp\Server\Attributes\Description;
use Laravel\Mcp\Server\Tool;
use Laravel\Mcp\Server\Tools\Annotations\IsDestructive;
use Laravel\Mcp\Server\Tools\Annotations\IsOpenWorld;
use Laravel\Mcp\Server\Tools\Annotations\IsReadOnly;

#[IsReadOnly(true)]
#[IsDestructive(false)]
#[IsOpenWorld(false)]
#[Description('Directs the caller to the Goodform workspace, where an authorized human can return a reviewed revision with a reason.')]
class RejectPostTool extends Tool
{
    public function handle(Request $request): Response
    {
        return Response::error(__('posts.approvals.errors.human_review_required'));
    }

    public function schema(JsonSchema $schema): array
    {
        return [
            'post_id' => $schema->string()->required()->description('UUID of the post waiting for approval.'),
        ];
    }
}
