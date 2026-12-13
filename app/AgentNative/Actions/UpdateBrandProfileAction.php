<?php

declare(strict_types=1);

namespace App\AgentNative\Actions;

use App\Actions\Goodform\BrandProfile;
use App\AgentNative\ActionContext;
use App\AgentNative\ActionPrivacy;
use App\AgentNative\Contracts\AgentNativeAction;

final class UpdateBrandProfileAction implements AgentNativeAction
{
    public function name(): string
    {
        return 'update-brand-profile';
    }

    public function description(): string
    {
        return 'Update the active workspace brand profile Markdown (max 24 KB UTF-8).';
    }

    public function httpMethod(): string
    {
        return 'PUT';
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
            'required' => ['brand_markdown'],
            'properties' => [
                'brand_markdown' => [
                    'type' => 'string',
                    'description' => 'Non-empty UTF-8 Markdown describing brand voice, audience, and constraints.',
                    'maxLength' => BrandProfile::MAX_BYTES,
                ],
            ],
            'additionalProperties' => false,
        ];
    }

    public function validationRules(): array
    {
        return [
            'brand_markdown' => ['required', 'string', 'max:'.BrandProfile::MAX_BYTES],
        ];
    }

    public function run(array $input, ActionContext $context): array
    {
        return BrandProfile::update($context->workspace, (string) $input['brand_markdown']);
    }
}
