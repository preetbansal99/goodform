<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\AgentNative;

use App\Actions\Agent\CancelAgentRun;
use App\Actions\Agent\StartAgentRun;
use App\AgentNative\A2a\AgentCardBuilder;
use App\AgentNative\ActionContext;
use App\AgentNative\ActionRegistry;
use App\AgentNative\ApplicationStateStore;
use App\Http\Controllers\Api\Controller;
use App\Models\AgentRun;
use App\Models\Workspace;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

final class A2aController extends Controller
{
    public function agentCard(AgentCardBuilder $builder): JsonResponse
    {
        return response()->json($builder->build());
    }

    public function rpc(
        Request $request,
        ActionRegistry $registry,
        ApplicationStateStore $stateStore,
    ): JsonResponse {
        $workspace = $request->user()->currentWorkspace;
        $this->authorize('view', $workspace);

        $payload = $request->json()->all();
        $id = $payload['id'] ?? null;
        $jsonrpc = $payload['jsonrpc'] ?? null;
        $method = $payload['method'] ?? null;
        $params = is_array($payload['params'] ?? null) ? $payload['params'] : [];

        if ($jsonrpc !== '2.0' || ! is_string($method) || $method === '') {
            return $this->rpcError($id, -32600, 'Invalid Request');
        }

        return match ($method) {
            'agent/capabilities' => $this->rpcResult($id, [
                'actions' => $registry->toCatalog(),
            ]),
            'tasks/send' => $this->handleTasksSend($id, $request, $workspace, $params),
            'tasks/get' => $this->handleTasksGet($id, $workspace, $params),
            'tasks/cancel' => $this->handleTasksCancel($id, $workspace, $params),
            'actions/invoke' => $this->handleActionsInvoke($id, $request, $workspace, $registry, $stateStore, $params),
            default => $this->rpcError($id, -32601, 'Method not found'),
        };
    }

    /**
     * @param  array<string, mixed>  $params
     */
    private function handleTasksSend(mixed $id, Request $request, Workspace $workspace, array $params): JsonResponse
    {
        $goal = $params['goal'] ?? null;
        if (! is_string($goal) || trim($goal) === '') {
            return $this->rpcError($id, -32602, 'Invalid params: goal is required');
        }

        $agentType = is_string($params['agent_type'] ?? null) && $params['agent_type'] !== ''
            ? $params['agent_type']
            : 'brain_strategist';

        $idempotencyKey = is_string($params['idempotency_key'] ?? null) && $params['idempotency_key'] !== ''
            ? $params['idempotency_key']
            : null;

        $result = StartAgentRun::execute(
            $workspace,
            $request->user(),
            [
                'agent_type' => $agentType,
                'goal' => trim($goal),
                'input' => is_array($params['input'] ?? null) ? $params['input'] : [],
            ],
            $idempotencyKey,
        );

        return $this->rpcResult($id, [
            'replayed' => $result['replayed'],
            'task' => $this->formatTask($result['run']),
        ]);
    }

    /**
     * @param  array<string, mixed>  $params
     */
    private function handleTasksGet(mixed $id, Workspace $workspace, array $params): JsonResponse
    {
        $taskId = $params['id'] ?? $params['task_id'] ?? null;
        if (! is_string($taskId) || $taskId === '') {
            return $this->rpcError($id, -32602, 'Invalid params: id is required');
        }

        $run = AgentRun::query()
            ->with('steps')
            ->where('workspace_id', $workspace->id)
            ->find($taskId);

        if (! $run instanceof AgentRun) {
            return $this->rpcError($id, -32004, 'Task not found');
        }

        return $this->rpcResult($id, $this->formatTask($run));
    }

    /**
     * @param  array<string, mixed>  $params
     */
    private function handleTasksCancel(mixed $id, Workspace $workspace, array $params): JsonResponse
    {
        $taskId = $params['id'] ?? $params['task_id'] ?? null;
        if (! is_string($taskId) || $taskId === '') {
            return $this->rpcError($id, -32602, 'Invalid params: id is required');
        }

        $run = AgentRun::query()
            ->where('workspace_id', $workspace->id)
            ->find($taskId);

        if (! $run instanceof AgentRun) {
            return $this->rpcError($id, -32004, 'Task not found');
        }

        $reason = is_string($params['reason'] ?? null) ? $params['reason'] : 'Cancelled via A2A protocol.';
        $cancelled = CancelAgentRun::execute($run, $reason);

        return $this->rpcResult($id, $this->formatTask($cancelled));
    }

    /**
     * @param  array<string, mixed>  $params
     */
    private function handleActionsInvoke(
        mixed $id,
        Request $request,
        Workspace $workspace,
        ActionRegistry $registry,
        ApplicationStateStore $stateStore,
        array $params,
    ): JsonResponse {
        $actionName = $params['action'] ?? $params['name'] ?? null;
        if (! is_string($actionName) || $actionName === '') {
            return $this->rpcError($id, -32602, 'Invalid params: action is required');
        }

        if ($registry->get($actionName) === null) {
            return $this->rpcError($id, -32601, sprintf('Action [%s] not found', $actionName));
        }

        $input = is_array($params['input'] ?? null) ? $params['input'] : [];

        // Never self-approve posts over the A2A surface.
        unset($input['auto_approve'], $input['self_approve']);

        $context = new ActionContext(
            workspace: $workspace,
            user: $request->user(),
            surface: 'a2a',
            idempotencyKey: is_string($params['idempotency_key'] ?? null) ? $params['idempotency_key'] : null,
            applicationState: $stateStore->snapshot($workspace, $request->user()),
        );

        $result = $registry->execute($actionName, $input, $context);

        return $this->rpcResult($id, [
            'action' => $actionName,
            'surface' => 'a2a',
            'data' => $result,
        ]);
    }

    /**
     * @return array<string, mixed>
     */
    private function formatTask(AgentRun $run): array
    {
        return [
            'id' => $run->id,
            'status' => [
                'state' => $run->status->value,
            ],
            'agent_type' => $run->agent_type,
            'goal' => $run->goal,
            'steps' => $run->relationLoaded('steps')
                ? $run->steps->map(static fn ($step): array => [
                    'id' => $step->id,
                    'step_number' => $step->step_number,
                    'kind' => $step->kind->value,
                    'status' => $step->status->value,
                    'tool_name' => $step->tool_name,
                ])->values()->all()
                : [],
            'result' => $run->result,
            'created_at' => $run->created_at?->toIso8601String(),
            'updated_at' => $run->updated_at?->toIso8601String(),
        ];
    }

    private function rpcResult(mixed $id, mixed $result): JsonResponse
    {
        return response()->json([
            'jsonrpc' => '2.0',
            'id' => $id,
            'result' => $result,
        ]);
    }

    private function rpcError(mixed $id, int $code, string $message, mixed $data = null): JsonResponse
    {
        $error = [
            'code' => $code,
            'message' => $message,
        ];

        if ($data !== null) {
            $error['data'] = $data;
        }

        return response()->json([
            'jsonrpc' => '2.0',
            'id' => $id,
            'error' => $error,
        ]);
    }
}
