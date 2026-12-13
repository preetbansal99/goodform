<?php

declare(strict_types=1);

namespace App\AgentNative\Actions;

use App\Actions\Goodform\BuildInstagramAudience;
use App\AgentNative\ActionContext;
use App\AgentNative\ActionPrivacy;
use App\AgentNative\Contracts\AgentNativeAction;
use App\Models\SocialAccount;
use Illuminate\Validation\ValidationException;

final class GetAudienceInsightsAction implements AgentNativeAction
{
    public function name(): string
    {
        return 'get-audience-insights';
    }

    public function description(): string
    {
        return 'Read workspace Instagram audience summary and saved creator references (redacted from durable chat history).';
    }

    public function httpMethod(): string
    {
        return 'GET';
    }

    public function ability(): string
    {
        return 'view';
    }

    public function privacy(): ActionPrivacy
    {
        return new ActionPrivacy(
            persistInChatHistory: false,
            persistInBrowser: true,
            requiresHumanReview: false,
        );
    }

    public function schema(): array
    {
        return [
            'type' => 'object',
            'properties' => [
                'channel_id' => ['type' => 'string', 'format' => 'uuid'],
            ],
            'additionalProperties' => false,
        ];
    }

    public function validationRules(): array
    {
        return [
            'channel_id' => ['nullable', 'uuid'],
        ];
    }

    public function run(array $input, ActionContext $context): array
    {
        $channels = BuildInstagramAudience::channels($context->workspace)->get();

        if (filled($input['channel_id'] ?? null)) {
            $selected = $channels->firstWhere('id', $input['channel_id']);
            if (! $selected instanceof SocialAccount) {
                throw ValidationException::withMessages([
                    'channel_id' => ['Instagram channel not found in this workspace.'],
                ]);
            }
        } else {
            $selected = $channels->first();
        }

        return [
            'channels' => $channels->map(fn (SocialAccount $channel): array => [
                'id' => $channel->id,
                'label' => $channel->handle_label ?: $channel->display_label,
            ])->values()->all(),
            'selected_channel_id' => $selected?->id,
            'audience' => $selected ? BuildInstagramAudience::summary($context->workspace, $selected) : null,
            'references' => $selected
                ? BuildInstagramAudience::references($context->workspace, $selected)
                    ->latest('updated_at')
                    ->orderBy('id')
                    ->get(['id', 'kind', 'label', 'note'])
                    ->toArray()
                : [],
        ];
    }
}
