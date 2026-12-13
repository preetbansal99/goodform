<?php

declare(strict_types=1);

namespace App\Mcp\Tools\Goodform;

use App\Actions\Post\Approval\RequestHumanReview;
use App\Mcp\Concerns\AuthorizesMcpTool;
use App\Models\Post;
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

#[IsReadOnly(false)]
#[IsDestructive(false)]
#[IsOpenWorld(false)]
#[Description('Submit a draft post for human review in the Goodform web workspace and return a clean awaiting_human_review handoff payload with the exact review_revision, content_hash, and workspace review_url. Never self-approves a post.')]
class RequestHumanReviewTool extends Tool
{
    use AuthorizesMcpTool;

    public function handle(Request $request): Response|ResponseFactory
    {
        $validated = $request->validate([
            'post_id' => ['required', 'uuid'],
            'review_revision' => ['nullable', 'integer', 'min:1'],
        ]);

        $workspace = $this->currentWorkspace($request);

        if (! $workspace instanceof Workspace) {
            return $workspace;
        }

        $post = Post::where('workspace_id', $workspace->id)->find($validated['post_id']);

        if (! $post) {
            return Response::error('Post not found.');
        }

        if ($denied = $this->denyUnlessCan($request, 'update', $post, 'Post not found.')) {
            return $denied;
        }

        $handoff = RequestHumanReview::execute(
            $post,
            $request->user(),
            isset($validated['review_revision']) ? (int) $validated['review_revision'] : null,
        );

        return Response::structured($handoff);
    }

    public function schema(JsonSchema $schema): array
    {
        return [
            'post_id' => $schema->string()->required()->description('UUID of the draft or pending_approval post to hand off for human review.'),
            'review_revision' => $schema->integer()->description('Optional expected review_revision to guard against concurrent edits.'),
        ];
    }
}
