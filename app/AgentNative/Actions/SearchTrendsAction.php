<?php

declare(strict_types=1);

namespace App\AgentNative\Actions;

use App\Actions\Goodform\PublicTrendDesk;
use App\Actions\Goodform\QueryPublicTrends;
use App\AgentNative\ActionContext;
use App\AgentNative\ActionPrivacy;
use App\AgentNative\Contracts\AgentNativeAction;

final class SearchTrendsAction implements AgentNativeAction
{
    public function __construct(
        private readonly PublicTrendDesk $desk,
    ) {}

    public function name(): string
    {
        return 'search-trends';
    }

    public function description(): string
    {
        return 'Query Goodform Public Trend Desk snapshots with source health, available_metrics, and cursor pagination.';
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
            'properties' => [
                'source' => ['type' => 'string', 'description' => 'Filter by source key (e.g. youtube, reddit, twitch).'],
                'query' => ['type' => 'string', 'description' => 'Substring search across title, category, and platform.'],
                'limit' => ['type' => 'integer', 'minimum' => 1, 'maximum' => QueryPublicTrends::MAX_LIMIT],
                'cursor' => ['type' => 'string'],
                'verbosity' => ['type' => 'string', 'enum' => ['summary', 'full']],
            ],
            'additionalProperties' => false,
        ];
    }

    public function validationRules(): array
    {
        return [
            'source' => ['nullable', 'string', 'max:64'],
            'query' => ['nullable', 'string', 'max:200'],
            'limit' => ['sometimes', 'integer', 'min:1', 'max:'.QueryPublicTrends::MAX_LIMIT],
            'cursor' => ['nullable', 'string', 'max:128'],
            'verbosity' => ['sometimes', 'string', 'in:summary,full'],
        ];
    }

    public function run(array $input, ActionContext $context): array
    {
        return QueryPublicTrends::execute($this->desk, $input);
    }
}
