<?php

declare(strict_types=1);

namespace App\AgentNative\Actions;

use App\Actions\Goodform\ExtractBrandProfile;
use App\AgentNative\ActionContext;
use App\AgentNative\ActionPrivacy;
use App\AgentNative\Contracts\AgentNativeAction;

final class ExtractBrandProfileAction implements AgentNativeAction
{
    public function __construct(
        private readonly ExtractBrandProfile $extractor,
    ) {}

    public function name(): string
    {
        return 'extract-brand-profile';
    }

    public function description(): string
    {
        return 'Extract a structured Brand Profile Markdown and brand kit from a public URL or social handle.';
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
            'properties' => [
                'url' => ['type' => 'string', 'maxLength' => 500],
                'handle' => ['type' => 'string', 'maxLength' => 120],
                'apply' => ['type' => 'boolean'],
                'allow_network' => ['type' => 'boolean'],
            ],
            'additionalProperties' => false,
        ];
    }

    public function validationRules(): array
    {
        return [
            'url' => ['nullable', 'string', 'max:500'],
            'handle' => ['nullable', 'string', 'max:120'],
            'apply' => ['nullable', 'boolean'],
            'allow_network' => ['nullable', 'boolean'],
        ];
    }

    public function run(array $input, ActionContext $context): array
    {
        return $this->extractor->handle(
            workspace: $context->workspace,
            url: isset($input['url']) ? (string) $input['url'] : null,
            handle: isset($input['handle']) ? (string) $input['handle'] : null,
            apply: (bool) ($input['apply'] ?? false),
            allowNetwork: (bool) ($input['allow_network'] ?? true),
        );
    }
}
