<?php

declare(strict_types=1);

namespace App\AgentNative\Actions;

use App\Actions\Analytics\BuildGoodformLearning;
use App\AgentNative\ActionContext;
use App\AgentNative\ActionPrivacy;
use App\AgentNative\Contracts\AgentNativeAction;
use App\Models\GoodformExperiment;
use App\Models\GoodformObservation;

final class GetLearningJournalAction implements AgentNativeAction
{
    public function __construct(
        private readonly BuildGoodformLearning $learning,
    ) {}

    public function name(): string
    {
        return 'get-learning-journal';
    }

    public function description(): string
    {
        return 'Read Goodform learning journal experiments, optionally restricted to prospective experiments only.';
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
                'prospective_only' => ['type' => 'boolean', 'default' => false],
                'limit' => ['type' => 'integer', 'minimum' => 1, 'maximum' => 50, 'default' => 25],
            ],
            'additionalProperties' => false,
        ];
    }

    public function validationRules(): array
    {
        return [
            'prospective_only' => ['sometimes', 'boolean'],
            'limit' => ['sometimes', 'integer', 'min:1', 'max:50'],
        ];
    }

    public function run(array $input, ActionContext $context): array
    {
        $experiments = collect($this->learning->report($context->workspace));

        if ((bool) ($input['prospective_only'] ?? false)) {
            $experiments = $experiments->filter(fn (array $item): bool => ! (bool) ($item['retrospective'] ?? false));
        }

        $limit = (int) ($input['limit'] ?? 25);

        return [
            'experiments' => $experiments->take($limit)->values()->all(),
            'total' => $experiments->count(),
            'factors' => GoodformExperiment::FACTORS,
            'metrics' => GoodformExperiment::METRICS,
            'windows' => GoodformObservation::WINDOWS,
        ];
    }
}
