<?php

declare(strict_types=1);

namespace App\AgentNative\A2a;

use App\AgentNative\ActionRegistry;
use App\AgentNative\Contracts\AgentNativeAction;

final class AgentCardBuilder
{
    public function __construct(
        private readonly ActionRegistry $registry,
    ) {}

    /**
     * Build the standard A2A Agent Card payload (/.well-known/agent.json).
     *
     * @return array<string, mixed>
     */
    public function build(): array
    {
        $skills = array_values(array_map(
            static fn (AgentNativeAction $action): array => [
                'id' => $action->name(),
                'name' => $action->name(),
                'description' => $action->description(),
                'inputSchema' => $action->schema(),
                'privacy' => $action->privacy()->toArray(),
            ],
            $this->registry->all(),
        ));

        return [
            'name' => 'Goodform',
            'description' => 'Goodform social media scheduling and content studio A2A agent surface.',
            'url' => rtrim((string) config('app.url'), '/').'/api/v1/a2a',
            'version' => '1.0.0',
            'capabilities' => [
                'streaming' => false,
                'pushNotifications' => false,
                'stateTransitionHistory' => true,
            ],
            'authentication' => [
                'schemes' => ['Bearer'],
            ],
            'defaultInputModes' => ['application/json', 'text/plain'],
            'defaultOutputModes' => ['application/json'],
            'skills' => $skills,
        ];
    }
}
