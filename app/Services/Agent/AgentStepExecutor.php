<?php

declare(strict_types=1);

namespace App\Services\Agent;

use App\Actions\Goodform\BrandProfile;
use App\Actions\Goodform\PublicTrendDesk;
use App\Actions\Goodform\QueryPublicTrends;
use App\Actions\Goodform\SpecialistBrief;
use App\Actions\Idea\GenerateIdea;
use App\Actions\Post\Approval\RequestHumanReview;
use App\Enums\Agent\AgentRunStatus;
use App\Enums\Agent\AgentStepKind;
use App\Enums\Agent\AgentStepStatus;
use App\Exceptions\ChatGptPlanException;
use App\Models\AgentRun;
use App\Models\AgentStep;
use App\Models\Post;
use App\Services\ChatGptPlan;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Log;
use RuntimeException;
use Throwable;

/**
 * Crash-safe, single-step executor for async AgentRuns.
 * Enforces monotonic state transitions, step/token/cost budgets, heartbeats,
 * and the non-negotiable human-approval invariant.
 */
final class AgentStepExecutor
{
    public function __construct(private readonly PublicTrendDesk $trendDesk) {}

    /**
     * Execute one step for `$run`. Returns the next step number to dispatch,
     * or null when the run has reached a terminal or paused state.
     */
    public function execute(AgentRun $run, int $expectedStep): ?int
    {
        $lock = Cache::lock("goodform:agent-run:step:{$run->id}", 120);

        if (! $lock->get()) {
            return null;
        }

        try {
            $run->refresh();

            if ($run->isTerminal() || $run->status === AgentRunStatus::AwaitingConsent) {
                return null;
            }

            if ($expectedStep <= $run->current_step) {
                return null;
            }

            if (! $run->hasRemainingBudget()) {
                $this->failRun($run, 'Agent run exhausted its step, token, or cost budget.');

                return null;
            }

            if ($run->status === AgentRunStatus::Queued) {
                $run->forceFill([
                    'status' => AgentRunStatus::Running,
                    'started_at' => $run->started_at ?? now(),
                    'last_heartbeat_at' => now(),
                ])->save();

                $run->appendEvent('run.started', [
                    'status' => AgentRunStatus::Running->value,
                    'summary' => 'Agent run started.',
                ]);
            } else {
                $run->touchHeartbeat();
            }

            $startedAt = microtime(true);
            $step = $this->createOrLoadStep($run, $expectedStep);

            if ($step->status->isTerminal()) {
                return null;
            }

            try {
                $outcome = $this->performStep($run, $step);
            } catch (Throwable $exception) {
                $durationMs = (int) round((microtime(true) - $startedAt) * 1000);
                $this->failRun($run, $exception->getMessage(), $step, $durationMs);

                return null;
            }

            $durationMs = (int) round((microtime(true) - $startedAt) * 1000);

            if (($outcome['awaiting_consent'] ?? false) === true) {
                $paused = DB::transaction(function () use ($run, $step, $outcome, $durationMs): bool {
                    $lockedRun = AgentRun::query()->lockForUpdate()->findOrFail($run->id);
                    if ($lockedRun->isTerminal()) {
                        return false;
                    }

                    $step->forceFill([
                        'status' => AgentStepStatus::AwaitingConsent,
                        'consent_status' => 'pending',
                        'tool_name' => $outcome['tool_name'] ?? $step->tool_name,
                        'tool_call_id' => $outcome['tool_call_id'] ?? $step->tool_call_id,
                        'input' => $outcome['input'] ?? $step->input,
                        'duration_ms' => $durationMs,
                    ])->save();

                    $lockedRun->forceFill([
                        'status' => AgentRunStatus::AwaitingConsent,
                        'current_step' => $step->step_number,
                        'last_heartbeat_at' => now(),
                    ])->save();

                    return true;
                });

                if (! $paused) {
                    return null;
                }

                $run->appendEvent('step.awaiting_consent', [
                    'step_number' => $step->step_number,
                    'status' => AgentRunStatus::AwaitingConsent->value,
                    'tool_name' => $step->tool_name,
                    'tool_call_id' => $step->tool_call_id,
                    'summary' => (string) ($outcome['summary'] ?? 'Waiting for user consent before continuing.'),
                ]);

                return null;
            }

            $promptTokens = (int) ($outcome['prompt_tokens'] ?? 0);
            $completionTokens = (int) ($outcome['completion_tokens'] ?? 0);
            $costMicros = (int) ($outcome['cost_micros'] ?? 0);
            $done = (bool) ($outcome['done'] ?? true);

            $completed = DB::transaction(function () use ($run, $step, $outcome, $promptTokens, $completionTokens, $costMicros, $durationMs, $done): bool {
                $lockedRun = AgentRun::query()->lockForUpdate()->findOrFail($run->id);
                if ($lockedRun->isTerminal()) {
                    return false;
                }

                $step->forceFill([
                    'kind' => $outcome['kind'] ?? $step->kind,
                    'status' => AgentStepStatus::Completed,
                    'tool_name' => $outcome['tool_name'] ?? $step->tool_name,
                    'output' => $outcome['output'] ?? [],
                    'prompt_tokens' => $promptTokens,
                    'completion_tokens' => $completionTokens,
                    'cost_micros' => $costMicros,
                    'duration_ms' => $durationMs,
                    'completed_at' => now(),
                ])->save();

                $updates = [
                    'current_step' => $step->step_number,
                    'prompt_tokens' => $lockedRun->prompt_tokens + $promptTokens,
                    'completion_tokens' => $lockedRun->completion_tokens + $completionTokens,
                    'cost_micros' => $lockedRun->cost_micros + $costMicros,
                    'last_heartbeat_at' => now(),
                ];

                if ($done) {
                    $updates['status'] = AgentRunStatus::Completed;
                    $updates['result'] = $outcome['result'] ?? $outcome['output'] ?? [];
                    $updates['completed_at'] = now();
                }

                $lockedRun->forceFill($updates)->save();

                return true;
            });

            if (! $completed) {
                return null;
            }

            $run->appendEvent('step.completed', [
                'step_number' => $step->step_number,
                'kind' => $step->kind->value,
                'status' => AgentStepStatus::Completed->value,
                'summary' => (string) ($outcome['summary'] ?? "Completed step {$step->step_number}."),
            ]);

            if ($done) {
                $run->appendEvent('run.completed', [
                    'status' => AgentRunStatus::Completed->value,
                    'summary' => (string) ($outcome['summary'] ?? 'Agent run completed.'),
                ]);

                return null;
            }

            return $step->step_number + 1;
        } finally {
            $lock->release();
        }
    }

    private function createOrLoadStep(AgentRun $run, int $stepNumber): AgentStep
    {
        return AgentStep::query()->firstOrCreate(
            [
                'agent_run_id' => $run->id,
                'step_number' => $stepNumber,
            ],
            [
                'kind' => $stepNumber === 1 ? AgentStepKind::Plan : AgentStepKind::Synthesis,
                'status' => AgentStepStatus::Running,
                'started_at' => now(),
            ],
        );
    }

    /**
     * Execute the requested specialist step.
     *
     * @return array<string, mixed>
     */
    private function performStep(AgentRun $run, AgentStep $step): array
    {
        $workspace = $run->workspace;
        $input = $run->input ?? [];

        if (isset(SpecialistBrief::TASKS[$run->agent_type]) && ($input['generate_content'] ?? false) === true && blank($input['post_id'] ?? null)) {
            return $this->generateContentIdea($run, $step);
        }

        if ($step->step_number === 1) {
            $brand = BrandProfile::read($workspace);
            $trends = QueryPublicTrends::execute($this->trendDesk, [
                'source' => isset($input['source']) && is_string($input['source']) ? $input['source'] : null,
                'query' => isset($input['query']) && is_string($input['query']) ? $input['query'] : null,
                'limit' => 10,
                'verbosity' => 'summary',
            ]);

            $needsReviewHandoff = filled($input['post_id'] ?? null);

            return [
                'kind' => AgentStepKind::Plan,
                'tool_name' => 'workspace:context_hydration',
                'output' => [
                    'brand_profile_hash' => $brand['hash'],
                    'brand_profile_bytes' => $brand['bytes'],
                    'trend_health_status' => $trends['health_status'],
                    'trend_item_count' => count($trends['items']),
                    'goal' => $run->goal,
                ],
                'result' => [
                    'goal' => $run->goal,
                    'brand_profile_hash' => $brand['hash'],
                    'trends' => $trends,
                ],
                'summary' => sprintf(
                    'Hydrated workspace context (%d trend items, health: %s).',
                    count($trends['items']),
                    $trends['health_status'],
                ),
                'done' => ! $needsReviewHandoff,
            ];
        }

        if (filled($input['post_id'] ?? null)) {
            $post = Post::query()
                ->where('workspace_id', $workspace->id)
                ->findOrFail((string) $input['post_id']);

            $handoff = RequestHumanReview::execute(
                $post,
                $run->user,
                isset($input['review_revision']) ? (int) $input['review_revision'] : null,
            );

            return [
                'kind' => AgentStepKind::HumanReviewHandoff,
                'tool_name' => 'request-human-review-tool',
                'output' => $handoff,
                'result' => $handoff,
                'summary' => 'Submitted draft for human review; waiting on workspace approval.',
                'done' => true,
            ];
        }

        return [
            'kind' => AgentStepKind::Synthesis,
            'output' => ['goal' => $run->goal],
            'result' => ['goal' => $run->goal],
            'summary' => 'Synthesized final agent output.',
            'done' => true,
        ];
    }

    /** @return array<string, mixed> */
    private function generateContentIdea(AgentRun $run, AgentStep $step): array
    {
        $user = $run->user;
        $workspace = $run->workspace;
        Gate::forUser($user)->authorize('view', $workspace);
        Gate::forUser($user)->authorize('useAi', $workspace->account);

        $plan = app(ChatGptPlan::class);
        $connection = ChatGptPlan::available() ? $plan->connection($workspace->id, $user->id) : null;
        if (! $connection?->canGenerate()) {
            throw new RuntimeException('Connect ChatGPT in Brain Studio before generating a content suggestion.');
        }

        $allowed = $connection->allows('agent');
        if (! $allowed && $step->step_number === 1) {
            return [
                'awaiting_consent' => true,
                'tool_name' => AgentStep::CHATGPT_IDEA_TOOL,
                'summary' => 'Waiting for permission to send your goal to ChatGPT.',
            ];
        }

        $consented = $allowed || $run->steps()
            ->where('step_number', 1)
            ->where('tool_name', AgentStep::CHATGPT_IDEA_TOOL)
            ->where('consent_status', 'approved')
            ->where('consented_by', $user->id)
            ->exists();
        if (! $consented) {
            throw new RuntimeException('The run owner must approve sending the goal to ChatGPT.');
        }

        try {
            $context = SpecialistBrief::context($run, $connection->allows('ideas'));
            $idea = GenerateIdea::execute(
                user: $user,
                business: $context['channel'] ?? 'Use the creator description in the goal',
                audience: 'Use the supplied audience evidence, brand profile and goal. Flag missing evidence.',
                notes: $run->goal,
                connection: $connection,
                context: $context,
                task: SpecialistBrief::TASKS[$run->agent_type],
            );
        } catch (ChatGptPlanException $exception) {
            throw $exception;
        } catch (Throwable $exception) {
            Log::warning('Goodform Agent ChatGPT generation failed.', ['run' => $run->id, 'exception' => $exception::class]);

            throw new RuntimeException('ChatGPT could not generate a content suggestion. Try starting a new run.');
        }

        if ($idea === null || blank($idea['body'])) {
            throw new RuntimeException('ChatGPT returned an empty content suggestion. Try starting a new run.');
        }

        return [
            'kind' => AgentStepKind::Synthesis,
            'tool_name' => AgentStep::CHATGPT_IDEA_TOOL,
            'result' => ['idea' => $idea],
            'summary' => 'ChatGPT generated a content suggestion.',
        ];
    }

    private function failRun(AgentRun $run, string $message, ?AgentStep $step = null, ?int $durationMs = null): void
    {
        $failed = DB::transaction(function () use ($run, $message, $step, $durationMs): bool {
            $lockedRun = AgentRun::query()->lockForUpdate()->findOrFail($run->id);
            if ($lockedRun->isTerminal()) {
                return false;
            }

            $step?->forceFill([
                'status' => AgentStepStatus::Failed,
                'error_message' => $message,
                'duration_ms' => $durationMs,
                'completed_at' => now(),
            ])->save();

            $lockedRun->forceFill([
                'status' => AgentRunStatus::Failed,
                'error_message' => $message,
                'completed_at' => now(),
                'last_heartbeat_at' => now(),
            ])->save();

            return true;
        });

        if (! $failed) {
            return;
        }

        if ($step !== null) {
            $run->appendEvent('step.failed', [
                'step_number' => $step->step_number,
                'status' => AgentStepStatus::Failed->value,
                'summary' => $message,
            ]);
        }

        $run->appendEvent('run.failed', [
            'status' => AgentRunStatus::Failed->value,
            'summary' => $message,
        ]);
    }
}
