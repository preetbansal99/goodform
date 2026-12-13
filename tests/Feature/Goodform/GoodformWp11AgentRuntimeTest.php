<?php

declare(strict_types=1);

use App\Actions\Agent\CancelAgentRun;
use App\Actions\Agent\StartAgentRun;
use App\Enums\Agent\AgentRunStatus;
use App\Enums\BrainFormat;
use App\Enums\BrainRunStatus;
use App\Jobs\Agent\ExecuteAgentStepJob;
use App\Models\AgentRun;
use App\Models\AgentStep;
use App\Models\GoodformBrainRun;
use App\Models\GoodformChatGptConnection;
use App\Models\User;
use App\Models\Workspace;
use App\Services\Agent\AgentStepExecutor;
use App\Services\ChatGptPlan;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;

it('enforces monotonic state transitions on AgentRunStatus', function () {
    expect(AgentRunStatus::Queued->canTransitionTo(AgentRunStatus::Running))->toBeTrue()
        ->and(AgentRunStatus::Running->canTransitionTo(AgentRunStatus::AwaitingConsent))->toBeTrue()
        ->and(AgentRunStatus::Running->canTransitionTo(AgentRunStatus::Completed))->toBeTrue()
        ->and(AgentRunStatus::Completed->canTransitionTo(AgentRunStatus::Running))->toBeFalse()
        ->and(AgentRunStatus::Cancelled->canTransitionTo(AgentRunStatus::Running))->toBeFalse()
        ->and(AgentRunStatus::TimedOut->canTransitionTo(AgentRunStatus::Completed))->toBeFalse();
});

it('starts an async agent run idempotently on the agents queue', function () {
    Queue::fake();

    $user = User::factory()->create();
    $workspace = Workspace::factory()->create([
        'user_id' => $user->id,
        'goodform_brand_profile' => '# Brand Voice',
    ]);

    $first = StartAgentRun::execute($workspace, $user, [
        'agent_type' => 'trend_researcher',
        'goal' => 'Find top AI creator angles',
    ], 'run-idem-1');

    $second = StartAgentRun::execute($workspace, $user, [
        'agent_type' => 'trend_researcher',
        'goal' => 'Find top AI creator angles',
    ], 'run-idem-1');

    expect($first['replayed'])->toBeFalse()
        ->and($second['replayed'])->toBeTrue()
        ->and($second['run']->id)->toBe($first['run']->id)
        ->and($first['run']->brand_profile_hash)->toBe(hash('sha256', '# Brand Voice'));

    Queue::assertPushed(ExecuteAgentStepJob::class, function (ExecuteAgentStepJob $job) use ($first): bool {
        return $job->agentRunId === $first['run']->id
            && $job->expectedStep === 1
            && $job->queue === 'agents';
    });
});

it('executes a step, records ordered events, and respects cancellation', function () {
    Queue::fake();

    $user = User::factory()->create();
    $workspace = Workspace::factory()->create(['user_id' => $user->id]);

    $started = StartAgentRun::execute($workspace, $user, [
        'agent_type' => 'trend_researcher',
        'goal' => 'Check latest trends',
    ]);

    $run = $started['run'];
    $nextStep = app(AgentStepExecutor::class)->execute($run, 1);

    $run->refresh();

    expect($nextStep)->toBeNull()
        ->and($run->status)->toBe(AgentRunStatus::Completed)
        ->and($run->current_step)->toBe(1)
        ->and($run->events()->pluck('seq')->all())->toBe([1, 2, 3, 4]);

    $cancelled = CancelAgentRun::execute($run, 'Too late');
    expect($cancelled->status)->toBe(AgentRunStatus::Completed);
});

it('runs Brain Strategist from a web session and returns a ChatGPT suggestion with saved or per-run consent', function (bool $saved) {
    config([
        'app.url' => 'http://127.0.0.1:8946',
        'goodform_brain.chatgpt_plan' => true,
        'trypost.self_hosted' => true,
    ]);

    $owner = User::factory()->create();
    $workspace = Workspace::factory()->for($owner, 'owner')->create(['account_id' => $owner->account_id]);
    $workspace->members()->attach($owner->id, membershipPivot('admin'));
    $owner->update(['current_workspace_id' => $workspace->id]);
    $member = User::factory()->create(['current_workspace_id' => $workspace->id, 'account_id' => $owner->account_id]);
    $workspace->members()->attach($member->id, membershipPivot('member'));

    GoodformChatGptConnection::query()->create([
        'workspace_id' => $workspace->id,
        'user_id' => $owner->id,
        'registration' => [
            'client_id' => 'test-client',
            'model' => 'test-model',
            'expires_at' => now()->addHour()->timestamp,
            'scopes' => ['chatgpt.tokens.use.direct'],
            'access_token' => 'test-access',
        ],
    ]);
    Queue::fake([ExecuteAgentStepJob::class]);
    $idea = ['title' => 'Repair a loose drawer handle', 'body' => 'Show the loose handle, then demonstrate how to tighten it.'];
    $events = 'data: '.json_encode(['type' => 'response.output_text.delta', 'delta' => json_encode($idea, JSON_THROW_ON_ERROR)], JSON_THROW_ON_ERROR)
        ."\n\ndata: {\"type\":\"response.completed\"}\n\n";
    Http::preventStrayRequests();
    Http::fake([ChatGptPlan::RESOURCE.'/responses' => Http::response($events, 200, ['Content-Type' => 'text/event-stream'])]);

    $catalog = route('goodform.agent.actions.index');
    $this->getJson($catalog)->assertUnauthorized();
    $this->actingAs($owner)->getJson($catalog)->assertOk()->assertJsonFragment(['name' => 'get-brand-profile']);
    $this->putJson(route('goodform.agent.state.update', 'navigation'), ['value' => ['url' => '/workspace']])
        ->assertOk()->assertJsonPath('value.url', '/workspace');
    $this->getJson(route('api.v1.agent-native.actions.index'))->assertUnauthorized();

    $goal = 'Suggest a practical woodworking post.';
    $runId = $this->postJson(route('goodform.agent.team.delegate'), [
        'specialist' => 'brain_strategist',
        'goal' => $goal,
        'input' => ['generate_content' => true],
    ])->assertAccepted()->json('data.id');

    $run = AgentRun::query()->findOrFail($runId);
    $executor = app(AgentStepExecutor::class);
    if ($saved) {
        $connection = GoodformChatGptConnection::query()->sole();
        $connection->permissions = ['agent' => true];
        $connection->save();
    }
    expect($executor->execute($run, 1))->toBeNull();
    if (! $saved) {
        $step = $run->steps()->sole();
        $this->getJson(route('goodform.agent.runs.show', $run))
            ->assertOk()
            ->assertJsonPath('data.status', 'awaiting_consent')
            ->assertJsonPath('data.steps.0.tool_name', AgentStep::CHATGPT_IDEA_TOOL);
        $consent = route('goodform.agent.runs.consent', $run);
        $this->actingAs($member)->postJson($consent, ['step_id' => $step->id, 'approved' => true])->assertForbidden();
        Http::assertNothingSent();

        $this->actingAs($owner)->postJson($consent, ['step_id' => $step->id, 'approved' => true])
            ->assertOk()->assertJsonPath('data.status', 'running');
        Queue::assertPushed(ExecuteAgentStepJob::class, fn (ExecuteAgentStepJob $job): bool => $job->agentRunId === $runId && $job->expectedStep === 2);
        expect($executor->execute($run, 2))->toBeNull();
    }
    $this->getJson(route('goodform.agent.runs.show', $run))
        ->assertOk()->assertJsonPath('data.status', 'completed')->assertJsonPath('data.result.idea', $idea);
    $this->getJson(route('goodform.agent.runs.events', $run))
        ->assertOk()->assertJsonFragment(['event_type' => 'run.completed']);
    $this->assertDatabaseCount('posts', 0);
    Http::assertSentCount(1);
    Http::assertSent(fn (Request $request): bool => $request->hasHeader('Authorization', 'Bearer test-access')
        && str_contains($request['instructions'], $goal) && $request['store'] === false);
})->with([true, false]);

it('recovers stuck agent runs and stuck brain runs via watchdog commands', function () {
    $user = User::factory()->create();
    $workspace = Workspace::factory()->create(['user_id' => $user->id]);

    $stuckAgent = AgentRun::query()->create([
        'workspace_id' => $workspace->id,
        'user_id' => $user->id,
        'agent_type' => 'brain_strategist',
        'status' => AgentRunStatus::Running,
        'goal' => 'Stalled run',
        'last_heartbeat_at' => now()->subMinutes(20),
    ]);

    $stuckBrain = GoodformBrainRun::query()->create([
        'workspace_id' => $workspace->id,
        'user_id' => $user->id,
        'format' => BrainFormat::Reel,
        'provider' => 'openai',
        'model' => 'gpt-4o',
        'configuration_hash' => str_repeat('a', 64),
        'brief_hash' => str_repeat('b', 64),
        'brief' => json_encode(['goal' => 'test'], JSON_THROW_ON_ERROR),
        'status' => BrainRunStatus::Running,
    ]);
    GoodformBrainRun::query()->whereKey($stuckBrain->id)->update(['updated_at' => now()->subMinutes(20)]);

    Artisan::call('goodform:recover-stuck-agent-runs');
    Artisan::call('goodform:recover-stuck-brain-runs');

    expect($stuckAgent->fresh()->status)->toBe(AgentRunStatus::TimedOut)
        ->and($stuckBrain->fresh()->status)->toBe(BrainRunStatus::Failed);
});
