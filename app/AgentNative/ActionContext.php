<?php

declare(strict_types=1);

namespace App\AgentNative;

use App\Models\User;
use App\Models\Workspace;
use InvalidArgumentException;

final readonly class ActionContext
{
    public const array SURFACES = ['ui', 'agent', 'http', 'mcp', 'a2a', 'cli'];

    /**
     * @param  array<string, mixed>  $applicationState
     */
    public function __construct(
        public Workspace $workspace,
        public User $user,
        public string $surface,
        public ?string $idempotencyKey = null,
        public array $applicationState = [],
    ) {
        if (! in_array($this->surface, self::SURFACES, true)) {
            throw new InvalidArgumentException(
                sprintf('Invalid surface [%s]. Expected one of: %s.', $this->surface, implode(', ', self::SURFACES))
            );
        }
    }
}
