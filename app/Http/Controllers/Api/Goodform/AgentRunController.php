<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\Goodform;

use App\Actions\Agent\CancelAgentRun;
use App\Actions\Agent\RespondToAgentConsent;
use App\Actions\Agent\StartAgentRun;
use App\Http\Controllers\Api\Controller;
use App\Models\AgentRun;
use App\Models\AgentRunEvent;
use App\Models\AgentStep;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

class AgentRunController extends Controller
{
    public const array ALLOWED_AGENT_TYPES = [
        'brain_strategist',
        'trend_researcher',
        'draft_assistant',
    ];

    public function index(Request $request): JsonResponse
    {
        $workspace = $request->user()->currentWorkspace;
        $this->authorize('view', $workspace);

        $validated = $request->validate([
            'status' => ['nullable', 'string', 'max:32'],
            'limit' => ['sometimes', 'integer', 'min:1', 'max:50'],
        ]);

        $query = AgentRun::query()
            ->where('workspace_id', $workspace->id)
            ->latest('created_at');

        if (filled($validated['status'] ?? null)) {
            $query->where('status', $validated['status']);
        }

        $runs = $query->limit((int) ($validated['limit'] ?? 20))->get();

        return response()->json([
            'data' => $runs->map(fn (AgentRun $run): array => $this->serializeRun($run))->values()->all(),
        ]);
    }

    public function store(Request $request): JsonResponse
    {
        $workspace = $request->user()->currentWorkspace;
        $this->authorize('view', $workspace);

        $validated = $request->validate([
            'agent_type' => ['required', 'string', Rule::in(self::ALLOWED_AGENT_TYPES)],
            'goal' => ['required', 'string', 'max:2000'],
            'input' => ['sometimes', 'array'],
            'max_steps' => ['sometimes', 'integer', 'min:1', 'max:'.StartAgentRun::MAX_ALLOWED_STEPS],
            'token_budget' => ['sometimes', 'integer', 'min:1000', 'max:250000'],
            'cost_budget_micros' => ['sometimes', 'integer', 'min:1000', 'max:10000000'],
            'correlation_id' => ['nullable', 'uuid'],
            'causation_id' => ['nullable', 'uuid'],
            'hop_depth' => ['sometimes', 'integer', 'min:0', 'max:2'],
        ]);

        $idempotencyKey = $request->header('Idempotency-Key') ?? $request->input('idempotency_key');

        $result = StartAgentRun::execute(
            $workspace,
            $request->user(),
            $validated,
            is_string($idempotencyKey) ? $idempotencyKey : null,
        );

        return response()
            ->json(['data' => $this->serializeRun($result['run'])], $result['replayed'] ? 200 : 202)
            ->header('X-Idempotency-Replayed', $result['replayed'] ? 'true' : 'false');
    }

    public function show(Request $request, AgentRun $agentRun): JsonResponse
    {
        $this->authorizeRun($request, $agentRun);
        $agentRun->load('steps');

        return response()->json([
            'data' => [
                ...$this->serializeRun($agentRun),
                'result' => $agentRun->result,
                'steps' => $agentRun->steps->map(fn (AgentStep $step): array => [
                    'id' => $step->id,
                    'step_number' => $step->step_number,
                    'kind' => $step->kind->value,
                    'status' => $step->status->value,
                    'tool_name' => $step->tool_name,
                    'tool_call_id' => $step->tool_call_id,
                    'consent_status' => $step->consent_status,
                    'prompt_tokens' => $step->prompt_tokens,
                    'completion_tokens' => $step->completion_tokens,
                    'cost_micros' => $step->cost_micros,
                    'duration_ms' => $step->duration_ms,
                    'output' => $step->output,
                    'error_message' => $step->error_message,
                    'started_at' => $step->started_at?->toIso8601String(),
                    'completed_at' => $step->completed_at?->toIso8601String(),
                ])->values()->all(),
            ],
        ]);
    }

    public function events(Request $request, AgentRun $agentRun): JsonResponse
    {
        $this->authorizeRun($request, $agentRun);

        $validated = $request->validate([
            'after_seq' => ['sometimes', 'integer', 'min:0'],
            'limit' => ['sometimes', 'integer', 'min:1', 'max:200'],
        ]);

        $afterSeq = (int) ($validated['after_seq'] ?? 0);
        $limit = (int) ($validated['limit'] ?? 50);

        $events = AgentRunEvent::query()
            ->where('agent_run_id', $agentRun->id)
            ->where('seq', '>', $afterSeq)
            ->orderBy('seq')
            ->limit($limit)
            ->get();

        return response()->json([
            'data' => [
                'agent_run_id' => $agentRun->id,
                'status' => $agentRun->status->value,
                'last_seq' => $events->last()?->seq ?? $afterSeq,
                'events' => $events->map(fn (AgentRunEvent $event): array => [
                    'id' => $event->id,
                    'seq' => $event->seq,
                    'event_type' => $event->event_type,
                    'payload' => $event->payload,
                    'created_at' => $event->created_at?->toIso8601String(),
                ])->values()->all(),
            ],
        ]);
    }

    public function cancel(Request $request, AgentRun $agentRun): JsonResponse
    {
        $this->authorizeRun($request, $agentRun);

        $validated = $request->validate([
            'reason' => ['nullable', 'string', 'max:300'],
        ]);

        $updated = CancelAgentRun::execute($agentRun, $validated['reason'] ?? null);

        return response()->json([
            'data' => $this->serializeRun($updated),
        ]);
    }

    public function consent(Request $request, AgentRun $agentRun): JsonResponse
    {
        $this->authorizeRun($request, $agentRun);

        $validated = $request->validate([
            'step_id' => ['required', 'uuid'],
            'approved' => ['required', 'boolean'],
            'note' => ['nullable', 'string', 'max:500'],
        ]);

        $updated = RespondToAgentConsent::execute(
            $agentRun,
            $request->user(),
            (string) $validated['step_id'],
            (bool) $validated['approved'],
            $validated['note'] ?? null,
        );

        return response()->json([
            'data' => $this->serializeRun($updated),
        ]);
    }

    private function authorizeRun(Request $request, AgentRun $agentRun): void
    {
        $workspace = $request->user()->currentWorkspace;
        $this->authorize('view', $workspace);

        if ($agentRun->workspace_id !== $workspace->id) {
            abort(404, 'Agent run not found.');
        }
    }

    /**
     * @return array<string, mixed>
     */
    private function serializeRun(AgentRun $run): array
    {
        return [
            'id' => $run->id,
            'workspace_id' => $run->workspace_id,
            'agent_type' => $run->agent_type,
            'status' => $run->status->value,
            'goal' => $run->goal,
            'current_step' => $run->current_step,
            'max_steps' => $run->max_steps,
            'prompt_tokens' => $run->prompt_tokens,
            'completion_tokens' => $run->completion_tokens,
            'token_budget' => $run->token_budget,
            'cost_micros' => $run->cost_micros,
            'cost_budget_micros' => $run->cost_budget_micros,
            'brand_profile_hash' => $run->brand_profile_hash,
            'error_message' => $run->error_message,
            'last_heartbeat_at' => $run->last_heartbeat_at?->toIso8601String(),
            'started_at' => $run->started_at?->toIso8601String(),
            'completed_at' => $run->completed_at?->toIso8601String(),
            'cancelled_at' => $run->cancelled_at?->toIso8601String(),
            'created_at' => $run->created_at?->toIso8601String(),
        ];
    }
}
