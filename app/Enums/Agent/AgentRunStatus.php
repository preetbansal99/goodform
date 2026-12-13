<?php

declare(strict_types=1);

namespace App\Enums\Agent;

enum AgentRunStatus: string
{
    case Queued = 'queued';
    case Running = 'running';
    case AwaitingConsent = 'awaiting_consent';
    case Completed = 'completed';
    case Failed = 'failed';
    case Cancelled = 'cancelled';
    case TimedOut = 'timed_out';

    public function isTerminal(): bool
    {
        return in_array($this, [
            self::Completed,
            self::Failed,
            self::Cancelled,
            self::TimedOut,
        ], true);
    }

    public function canTransitionTo(self $next): bool
    {
        if ($this === $next) {
            return true;
        }

        if ($this->isTerminal()) {
            return false;
        }

        return match ($this) {
            self::Queued => in_array($next, [self::Running, self::Cancelled, self::Failed, self::TimedOut], true),
            self::Running => in_array($next, [self::AwaitingConsent, self::Completed, self::Failed, self::Cancelled, self::TimedOut], true),
            self::AwaitingConsent => in_array($next, [self::Running, self::Cancelled, self::Failed, self::TimedOut], true),
            default => false,
        };
    }
}
