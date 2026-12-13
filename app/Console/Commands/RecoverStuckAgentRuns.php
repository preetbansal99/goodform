<?php

declare(strict_types=1);

namespace App\Console\Commands;

use App\Enums\Agent\AgentRunStatus;
use App\Models\AgentRun;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;

class RecoverStuckAgentRuns extends Command
{
    protected $signature = 'goodform:recover-stuck-agent-runs
        {--running-minutes=10 : Minutes without heartbeat before a running agent run times out}
        {--queued-minutes=30 : Minutes before an unstarted queued agent run times out}';

    protected $description = 'Recover agent runs stuck in running or queued states past their heartbeat timeout.';

    public function handle(): int
    {
        $runningCutoff = now()->subMinutes(max(1, (int) $this->option('running-minutes')));
        $queuedCutoff = now()->subMinutes(max(1, (int) $this->option('queued-minutes')));

        $stuckIds = AgentRun::query()
            ->where(function ($query) use ($runningCutoff, $queuedCutoff): void {
                $query->where(function ($running) use ($runningCutoff): void {
                    $running->where('status', AgentRunStatus::Running->value)
                        ->where(function ($hb) use ($runningCutoff): void {
                            $hb->where('last_heartbeat_at', '<=', $runningCutoff)
                                ->orWhere(function ($fallback) use ($runningCutoff): void {
                                    $fallback->whereNull('last_heartbeat_at')
                                        ->where('updated_at', '<=', $runningCutoff);
                                });
                        });
                })->orWhere(function ($queued) use ($queuedCutoff): void {
                    $queued->where('status', AgentRunStatus::Queued->value)
                        ->where('created_at', '<=', $queuedCutoff);
                });
            })
            ->pluck('id');

        $recovered = 0;

        foreach ($stuckIds as $id) {
            $updated = DB::transaction(function () use ($id): ?AgentRun {
                $run = AgentRun::query()->lockForUpdate()->find($id);

                if (! $run instanceof AgentRun || ! in_array($run->status, [AgentRunStatus::Running, AgentRunStatus::Queued], true)) {
                    return null;
                }

                $run->forceFill([
                    'status' => AgentRunStatus::TimedOut,
                    'error_message' => 'Agent run timed out after missing worker heartbeats.',
                    'completed_at' => now(),
                ])->save();

                return $run;
            });

            if ($updated instanceof AgentRun) {
                $updated->appendEvent('run.timed_out', [
                    'status' => AgentRunStatus::TimedOut->value,
                    'summary' => 'Agent run recovered by watchdog after missing heartbeats.',
                ]);
                $recovered++;
            }
        }

        $this->info("Recovered {$recovered} stuck agent run(s).");

        return self::SUCCESS;
    }
}
