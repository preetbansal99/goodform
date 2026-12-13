<?php

declare(strict_types=1);

namespace App\Actions\Agent;

use App\Enums\Agent\AgentRunStatus;
use App\Enums\Agent\AgentStepStatus;
use App\Jobs\Agent\ExecuteAgentStepJob;
use App\Models\AgentRun;
use App\Models\AgentStep;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * Records user consent for a paused tool-execution step.
 * Never approves or publishes social posts (post approval remains exclusively
 * bound to PostApproval::digest() in the Goodform review flow).
 */
final class RespondToAgentConsent
{
    public static function execute(AgentRun $run, User $actor, string $stepId, bool $approved, ?string $note = null): AgentRun
    {
        $nextStep = DB::transaction(function () use ($run, $actor, $stepId, $approved, $note): ?int {
            $lockedRun = AgentRun::query()->lockForUpdate()->findOrFail($run->id);

            if ($lockedRun->status !== AgentRunStatus::AwaitingConsent) {
                throw ValidationException::withMessages([
                    'run' => 'This agent run is not waiting for tool consent.',
                ]);
            }

            $step = AgentStep::query()
                ->where('agent_run_id', $lockedRun->id)
                ->where('status', AgentStepStatus::AwaitingConsent->value)
                ->lockForUpdate()
                ->find($stepId);

            if (! $step instanceof AgentStep) {
                throw ValidationException::withMessages([
                    'step_id' => 'No pending consent step found for this agent run.',
                ]);
            }

            abort_if($step->tool_name === AgentStep::CHATGPT_IDEA_TOOL && $lockedRun->user_id !== $actor->id, 403);

            $step->forceFill([
                'consent_status' => $approved ? 'approved' : 'denied',
                'consented_by' => $actor->id,
                'consented_at' => now(),
                'status' => $approved ? AgentStepStatus::Completed : AgentStepStatus::Skipped,
                'completed_at' => now(),
                'output' => [
                    ...($step->output ?? []),
                    'consent_note' => $note,
                ],
            ])->save();

            if ($approved) {
                $lockedRun->forceFill([
                    'status' => AgentRunStatus::Running,
                    'last_heartbeat_at' => now(),
                ])->save();

                return $step->step_number + 1;
            }

            $lockedRun->forceFill([
                'status' => AgentRunStatus::Cancelled,
                'cancelled_at' => now(),
                'completed_at' => now(),
                'last_heartbeat_at' => now(),
            ])->save();

            return null;
        });

        $run->refresh();

        $run->appendEvent($approved ? 'consent.approved' : 'consent.denied', [
            'status' => $run->status->value,
            'step_id' => $stepId,
            'summary' => $approved ? 'Tool consent approved; resuming agent run.' : 'Tool consent denied; agent run cancelled.',
        ]);

        if ($nextStep !== null) {
            ExecuteAgentStepJob::dispatch($run->id, $nextStep)->afterCommit();
        }

        return $run;
    }
}
