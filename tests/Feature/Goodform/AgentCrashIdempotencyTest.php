<?php

declare(strict_types=1);

use App\Actions\Agent\StartAgentRun;
use App\Enums\Agent\AgentRunStatus;
use App\Jobs\Agent\ExecuteAgentStepJob;
use App\Models\AgentRun;
use App\Models\User;
use App\Models\Workspace;
use Illuminate\Support\Facades\Queue;

it('handles mid-step worker crashes cleanly and prevents duplicate runs on idempotent retry', function () {
    Queue::fake();

    $user = User::factory()->create();
    $workspace = Workspace::factory()->create(['user_id' => $user->id]);

    $first = StartAgentRun::execute($workspace, $user, [
        'agent_type' => 'brain_strategist',
        'goal' => 'Draft weekly hooks',
    ], 'crash-idem-key-1');

    $job = new ExecuteAgentStepJob($first['run']->id, 1);
    $job->failed(new RuntimeException('Simulated worker OOM crash'));

    $failedRun = $first['run']->fresh();
    expect($failedRun->status)->toBe(AgentRunStatus::Failed)
        ->and($failedRun->error_message)->toBe('Simulated worker OOM crash');

    $retry = StartAgentRun::execute($workspace, $user, [
        'agent_type' => 'brain_strategist',
        'goal' => 'Draft weekly hooks',
    ], 'crash-idem-key-1');

    expect($retry['replayed'])->toBeTrue()
        ->and($retry['run']->id)->toBe($first['run']->id)
        ->and(AgentRun::query()->where('workspace_id', $workspace->id)->count())->toBe(1);
});
