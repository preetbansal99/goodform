<?php

declare(strict_types=1);

namespace App\AgentNative\Actions;

use App\Actions\Analytics\BuildAnalyticsDiagnostics;
use App\AgentNative\ActionContext;
use App\AgentNative\ActionPrivacy;
use App\AgentNative\Contracts\AgentNativeAction;

final class GetBestTimeHeatmapAction implements AgentNativeAction
{
    public function __construct(
        private readonly BuildAnalyticsDiagnostics $diagnostics,
    ) {}

    public function name(): string
    {
        return 'get-best-time-heatmap';
    }

    public function description(): string
    {
        return 'Compute the workspace 7x24 Best-Time-to-Post heatmap and top recommended publishing slots.';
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
                'timezone' => ['type' => 'string', 'maxLength' => 64],
            ],
            'additionalProperties' => false,
        ];
    }

    public function validationRules(): array
    {
        return [
            'timezone' => ['nullable', 'timezone'],
        ];
    }

    public function run(array $input, ActionContext $context): array
    {
        return $this->diagnostics->bestTimeHeatmap(
            workspace: $context->workspace,
            timezone: (string) ($input['timezone'] ?? 'UTC'),
        );
    }
}
