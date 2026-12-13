<?php

declare(strict_types=1);

namespace App\Events;

use App\Models\AgentRunEvent;
use Illuminate\Broadcasting\InteractsWithSockets;
use Illuminate\Broadcasting\PrivateChannel;
use Illuminate\Contracts\Broadcasting\ShouldBroadcast;
use Illuminate\Foundation\Events\Dispatchable;
use Illuminate\Queue\SerializesModels;

class AgentRunEventEmitted implements ShouldBroadcast
{
    use Dispatchable, InteractsWithSockets, SerializesModels;

    /** @var array{id: string, agent_run_id: string, seq: int, event_type: string, summary: string|null, status: string|null, step_number: int|null, created_at: string|null} */
    public array $envelope;

    public function __construct(AgentRunEvent $event)
    {
        $this->envelope = $event->toCompactEnvelope();
    }

    /**
     * @return array<int, PrivateChannel>
     */
    public function broadcastOn(): array
    {
        return [
            new PrivateChannel('agent-run.'.$this->envelope['agent_run_id']),
        ];
    }

    public function broadcastAs(): string
    {
        return 'agent.run.event';
    }

    /**
     * @return array{id: string, agent_run_id: string, seq: int, event_type: string, summary: string|null, status: string|null, step_number: int|null, created_at: string|null}
     */
    public function broadcastWith(): array
    {
        return $this->envelope;
    }
}
