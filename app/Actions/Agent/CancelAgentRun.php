<?php

declare(strict_types=1);

namespace App\Actions\Agent;

use App\Enums\Agent\AgentRunStatus;
use App\Models\AgentRun;
use Illuminate\Support\Facades\DB;

final class CancelAgentRun
{
    public static function execute(AgentRun $run, ?string $reason = null): AgentRun
    {
        $cancelled = DB::transaction(function () use ($run): bool {
            $locked = AgentRun::query()->lockForUpdate()->findOrFail($run->id);

            if ($locked->isTerminal()) {
                return false;
            }

            $locked->forceFill([
                'status' => AgentRunStatus::Cancelled,
                'cancelled_at' => now(),
                'completed_at' => now(),
                'last_heartbeat_at' => now(),
            ])->save();

            return true;
        });

        $run->refresh();

        if ($cancelled) {
            $run->appendEvent('run.cancelled', [
                'status' => AgentRunStatus::Cancelled->value,
                'summary' => $reason ?: 'Agent run cancelled by user.',
            ]);
        }

        return $run;
    }
}
