<?php

declare(strict_types=1);

namespace App\AgentNative\Actions;

use App\AgentNative\ActionContext;
use App\AgentNative\ActionPrivacy;
use App\AgentNative\Contracts\AgentNativeAction;
use App\Models\Post;
use App\Models\PostAutoPlug;
use Illuminate\Validation\ValidationException;

final class ConfigureAutoPlugAction implements AgentNativeAction
{
    public function name(): string
    {
        return 'configure-auto-plug';
    }

    public function description(): string
    {
        return 'Attach a scheduled first comment or engagement milestone auto-plug to a workspace post.';
    }

    public function httpMethod(): string
    {
        return 'POST';
    }

    public function ability(): string
    {
        return 'update';
    }

    public function privacy(): ActionPrivacy
    {
        return new ActionPrivacy(
            persistInChatHistory: true,
            persistInBrowser: true,
            requiresHumanReview: false,
        );
    }

    public function schema(): array
    {
        return [
            'type' => 'object',
            'required' => ['post_id', 'trigger_type', 'body'],
            'properties' => [
                'post_id' => ['type' => 'string', 'format' => 'uuid'],
                'trigger_type' => ['type' => 'string', 'enum' => ['delay', 'milestone']],
                'delay_minutes' => ['type' => 'integer', 'minimum' => 0, 'maximum' => 1440],
                'metric' => ['type' => 'string', 'enum' => ['likes', 'replies', 'reposts', 'views']],
                'threshold' => ['type' => 'integer', 'minimum' => 1],
                'body' => ['type' => 'string', 'maxLength' => 1000],
            ],
            'additionalProperties' => false,
        ];
    }

    public function validationRules(): array
    {
        return [
            'post_id' => ['required', 'uuid'],
            'trigger_type' => ['required', 'in:delay,milestone'],
            'delay_minutes' => ['nullable', 'integer', 'min:0', 'max:1440'],
            'metric' => ['nullable', 'in:likes,replies,reposts,views'],
            'threshold' => ['nullable', 'integer', 'min:1'],
            'body' => ['required', 'string', 'max:1000'],
        ];
    }

    public function run(array $input, ActionContext $context): array
    {
        $post = Post::query()
            ->where('workspace_id', $context->workspace->id)
            ->find($input['post_id']);

        if ($post === null) {
            throw ValidationException::withMessages(['post_id' => 'Post not found in active workspace.']);
        }

        $plug = PostAutoPlug::create([
            'workspace_id' => $context->workspace->id,
            'post_id' => $post->id,
            'trigger_type' => (string) $input['trigger_type'],
            'delay_minutes' => isset($input['delay_minutes']) ? (int) $input['delay_minutes'] : null,
            'metric' => isset($input['metric']) ? (string) $input['metric'] : null,
            'threshold' => isset($input['threshold']) ? (int) $input['threshold'] : null,
            'body' => trim((string) $input['body']),
            'enabled' => true,
            'status' => 'pending',
        ]);

        return $plug->toArray();
    }
}
