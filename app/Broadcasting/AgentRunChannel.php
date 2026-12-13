<?php

declare(strict_types=1);

namespace App\Broadcasting;

use App\Models\AgentRun;
use App\Models\User;

class AgentRunChannel
{
    public function join(User $user, AgentRun $agentRun): bool
    {
        return $agentRun->workspace !== null && $agentRun->workspace->hasMember($user);
    }
}
