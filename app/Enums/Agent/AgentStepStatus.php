<?php

declare(strict_types=1);

namespace App\Enums\Agent;

enum AgentStepStatus: string
{
    case Pending = 'pending';
    case Running = 'running';
    case AwaitingConsent = 'awaiting_consent';
    case Completed = 'completed';
    case Failed = 'failed';
    case Skipped = 'skipped';

    public function isTerminal(): bool
    {
        return in_array($this, [
            self::Completed,
            self::Failed,
            self::Skipped,
        ], true);
    }
}
