<?php

declare(strict_types=1);

namespace App\Jobs\Agent;

use App\Enums\Agent\AgentRunStatus;
use App\Models\AgentRun;
use App\Services\Agent\AgentStepExecutor;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldBeUnique;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;
use Throwable;

class ExecuteAgentStepJob implements ShouldBeUnique, ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable, SerializesModels;

    public int $tries = 1;

    public int $maxExceptions = 1;

    public int $timeout = 300;

    public int $uniqueFor = 300;

    public function __construct(
        public readonly string $agentRunId,
        public readonly int $expectedStep,
    ) {
        $this->onQueue('agents');

        if (config('queue.default') === 'database' && is_array(config('queue.connections.database_agents'))) {
            $this->onConnection('database_agents');
        }
    }

    public function uniqueId(): string
    {
        return "agent-run:{$this->agentRunId}:step:{$this->expectedStep}";
    }

    public function handle(AgentStepExecutor $executor): void
    {
        $run = AgentRun::query()->find($this->agentRunId);

        if (! $run instanceof AgentRun || $run->isTerminal()) {
            return;
        }

        $nextStep = $executor->execute($run, $this->expectedStep);

        if ($nextStep !== null) {
            self::dispatch($run->id, $nextStep)->afterCommit();
        }
    }

    public function failed(Throwable $exception): void
    {
        $run = AgentRun::query()->find($this->agentRunId);

        if (! $run instanceof AgentRun || $run->isTerminal()) {
            return;
        }

        $run->forceFill([
            'status' => AgentRunStatus::Failed,
            'error_message' => $exception->getMessage(),
            'completed_at' => now(),
            'last_heartbeat_at' => now(),
        ])->save();

        $run->appendEvent('run.failed', [
            'status' => AgentRunStatus::Failed->value,
            'summary' => $exception->getMessage(),
        ]);
    }
}
