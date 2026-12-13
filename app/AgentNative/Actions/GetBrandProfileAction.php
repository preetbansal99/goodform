<?php

declare(strict_types=1);

namespace App\AgentNative\Actions;

use App\Actions\Goodform\BrandProfile;
use App\AgentNative\ActionContext;
use App\AgentNative\ActionPrivacy;
use App\AgentNative\Contracts\AgentNativeAction;

final class GetBrandProfileAction implements AgentNativeAction
{
    public function name(): string
    {
        return 'get-brand-profile';
    }

    public function description(): string
    {
        return 'Read the active workspace brand profile Markdown, content hash, and byte size.';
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
            persistInChatHistory: true,
            persistInBrowser: true,
            requiresHumanReview: false,
        );
    }

    public function schema(): array
    {
        return [
            'type' => 'object',
            'properties' => new \stdClass(),
            'additionalProperties' => false,
        ];
    }

    public function validationRules(): array
    {
        return [];
    }

    public function run(array $input, ActionContext $context): array
    {
        return BrandProfile::read($context->workspace);
    }
}
