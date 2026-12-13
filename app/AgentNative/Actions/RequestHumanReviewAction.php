<?php

declare(strict_types=1);

namespace App\AgentNative\Actions;

use App\Actions\Post\Approval\RequestHumanReview;
use App\AgentNative\ActionContext;
use App\AgentNative\ActionPrivacy;
use App\AgentNative\Contracts\AgentNativeAction;
use App\AgentNative\PrivacyRedactor;
use App\Models\Post;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\ValidationException;

final class RequestHumanReviewAction implements AgentNativeAction
{
    public function name(): string
    {
        return 'request-human-review';
    }

    public function description(): string
    {
        return 'Prepare a revision-bound human review handoff for a draft post. Never self-approves posts.';
    }

    public function httpMethod(): string
    {
        return 'POST';
    }

    public function ability(): string
    {
        return 'createPost';
    }

    public function privacy(): ActionPrivacy
    {
        return new ActionPrivacy(
            persistInChatHistory: true,
            persistInBrowser: false,
            requiresHumanReview: true,
        );
    }

    public function schema(): array
    {
        return [
            'type' => 'object',
            'required' => ['post_id'],
            'properties' => [
                'post_id' => ['type' => 'string', 'format' => 'uuid'],
                'review_revision' => ['type' => 'integer', 'minimum' => 1],
            ],
            'additionalProperties' => false,
        ];
    }

    public function validationRules(): array
    {
        return [
            'post_id' => ['required', 'uuid'],
            'review_revision' => ['nullable', 'integer', 'min:1'],
        ];
    }

    public function run(array $input, ActionContext $context): array
    {
        $post = Post::query()
            ->where('workspace_id', $context->workspace->id)
            ->find($input['post_id']);

        if (! $post instanceof Post) {
            throw ValidationException::withMessages([
                'post_id' => ['Post not found in this workspace.'],
            ]);
        }

        Gate::forUser($context->user)->authorize('update', $post);

        $handoff = RequestHumanReview::execute(
            $post,
            $context->user,
            isset($input['review_revision']) ? (int) $input['review_revision'] : null,
        );

        $handoff['opaque_approval_id'] = PrivacyRedactor::issueOpaqueApprovalId(
            $context->workspace->id,
            $this->name(),
            [
                'post_id' => $post->id,
                'review_revision' => $handoff['review_revision'] ?? null,
                'digest' => $handoff['digest'] ?? null,
            ],
        );

        return $handoff;
    }
}
