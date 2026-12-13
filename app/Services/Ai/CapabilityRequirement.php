<?php

declare(strict_types=1);

namespace App\Services\Ai;

final readonly class CapabilityRequirement
{
    public function __construct(
        public bool $vision = false,
        public bool $tools = false,
        public bool $structuredOutput = false,
        public bool $streamingWithTools = false,
        public int $minContextTokens = 0,
    ) {}
}
