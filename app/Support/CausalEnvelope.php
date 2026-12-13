<?php

declare(strict_types=1);

namespace App\Support;

use Illuminate\Support\Str;

/**
 * Loop-proof causal envelope for domain events, webhooks, and agent triggers.
 * Enforces hop_depth <= 2, suppresses agent-originated trigger echoes,
 * and caps automatic revisions at auto_revision_count <= 2.
 */
final readonly class CausalEnvelope
{
    public const int MAX_HOP_DEPTH = 2;

    public const int MAX_AUTO_REVISIONS = 2;

    public function __construct(
        public string $correlationId,
        public ?string $causationId = null,
        public string $actorType = 'user',
        public int $hopDepth = 0,
        public ?string $originAgentRunId = null,
    ) {}

    public static function root(string $actorType = 'user', ?string $originAgentRunId = null): self
    {
        return new self(
            correlationId: (string) Str::uuid7(),
            causationId: null,
            actorType: $actorType,
            hopDepth: 0,
            originAgentRunId: $originAgentRunId,
        );
    }

    public function nextHop(string $causationId, string $actorType = 'agent', ?string $originAgentRunId = null): self
    {
        return new self(
            correlationId: $this->correlationId,
            causationId: $causationId,
            actorType: $actorType,
            hopDepth: $this->hopDepth + 1,
            originAgentRunId: $originAgentRunId ?? $this->originAgentRunId,
        );
    }

    /**
     * Suppress automated agent triggers when the event originated from an agent,
     * exceeded MAX_HOP_DEPTH, or carries Goodform webhook origin headers.
     *
     * @param  array<string, string|null>  $headers
     */
    public function shouldSuppressTrigger(array $headers = []): bool
    {
        if ($this->actorType === 'agent') {
            return true;
        }

        if ($this->hopDepth >= self::MAX_HOP_DEPTH) {
            return true;
        }

        if ($this->originAgentRunId !== null && trim($this->originAgentRunId) !== '') {
            return true;
        }

        foreach ($headers as $name => $value) {
            if (
                in_array(strtolower($name), ['x-goodform-origin-run-id', 'x-goodform-delivery-id'], true)
                && is_string($value)
                && trim($value) !== ''
            ) {
                return true;
            }
        }

        return false;
    }

    public static function canAutoRevise(int $currentAutoRevisionCount, bool $autoReviseRequested): bool
    {
        return $autoReviseRequested && $currentAutoRevisionCount < self::MAX_AUTO_REVISIONS;
    }

    /**
     * @return array<string, mixed>
     */
    public function toArray(): array
    {
        return [
            'correlation_id' => $this->correlationId,
            'causation_id' => $this->causationId,
            'actor_type' => $this->actorType,
            'hop_depth' => $this->hopDepth,
            'origin_agent_run_id' => $this->originAgentRunId,
        ];
    }
}
