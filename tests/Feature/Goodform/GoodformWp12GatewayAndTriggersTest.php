<?php

declare(strict_types=1);

use App\Exceptions\Ai\CircuitOpenException;
use App\Exceptions\Ai\StaleContextException;
use App\Exceptions\Ai\TruncatedReasoningException;
use App\Exceptions\Ai\UnsupportedCapabilityException;
use App\Models\User;
use App\Models\Workspace;
use App\Services\Ai\BudgetGuard;
use App\Services\Ai\CapabilityRequirement;
use App\Services\Ai\CircuitBreaker;
use App\Services\Ai\MessageAdapter;
use App\Services\Ai\ModelGateway;
use App\Services\Ai\OllamaAdapter;
use App\Services\Ai\ThinkTagNormalizer;
use App\Services\Goodform\ContextPreconditionGuard;
use App\Services\Goodform\ProspectiveMemoryGate;
use App\Support\CausalEnvelope;
use Illuminate\Validation\ValidationException;

it('fails fast on unsupported model capabilities with FallbackPolicy::None', function () {
    $gateway = new ModelGateway(new CircuitBreaker, new BudgetGuard);

    expect(fn () => $gateway->resolve(
        'ollama',
        'deepseek-r1:8b',
        new CapabilityRequirement(vision: true, tools: true),
    ))->toThrow(UnsupportedCapabilityException::class);
});

it('extracts think blocks, throws on unclosed think tags, and avoids qwen3 think:false grammar bug', function () {
    $parsed = ThinkTagNormalizer::normalize("<think>step 1</think>\n{\"ok\":true}");
    expect($parsed['reasoning'])->toBe('step 1')
        ->and($parsed['content'])->toBe('{"ok":true}');

    expect(fn () => ThinkTagNormalizer::normalize('<think>unfinished reasoning'))
        ->toThrow(TruncatedReasoningException::class);

    $qwenOptions = ThinkTagNormalizer::ollamaThinkOptions('qwen3.5:9b', structuredFormat: true, wantsReasoning: false);
    expect($qwenOptions)->toBe(['think' => 'low']);
});

it('adapts tool_call_id to 9 alphanumeric chars for Mistral and merges turns for Anthropic', function () {
    $mistral = MessageAdapter::adapt('mistral', [
        ['role' => 'tool', 'tool_call_id' => 'call_abc-123-very-long-id', 'content' => 'ok'],
    ]);

    expect(strlen($mistral[0]['tool_call_id']))->toBe(9)
        ->and(ctype_alnum($mistral[0]['tool_call_id']))->toBeTrue();

    $anthropic = MessageAdapter::adapt('anthropic', [
        ['role' => 'user', 'content' => 'First'],
        ['role' => 'user', 'content' => 'Second'],
        ['role' => 'tool', 'tool_call_id' => 't1', 'content' => 'r1'],
        ['role' => 'tool', 'tool_call_id' => 't2', 'content' => 'r2'],
    ]);

    expect($anthropic)->toHaveCount(2)
        ->and($anthropic[0]['content'])->toBe("First\n\nSecond")
        ->and($anthropic[1]['role'])->toBe('user')
        ->and($anthropic[1]['content'])->toHaveCount(2);
});

it('opens circuit breaker after 5 consecutive failures and reconciles budget in finally', function () {
    $cb = new CircuitBreaker;
    for ($i = 0; $i < 5; $i++) {
        $cb->recordFailure('openai', 'gpt-4o-test');
    }
    expect(fn () => $cb->assertClosed('openai', 'gpt-4o-test'))->toThrow(CircuitOpenException::class);
    $cb->recordSuccess('openai', 'gpt-4o-test');
    expect($cb->isOpen('openai', 'gpt-4o-test'))->toBeFalse();

    $budget = new BudgetGuard;
    $res = $budget->guard('ws-budget-test', 'goodform_strategist', 5000, 10000, fn (): array => [
        'result' => 'ok',
        'actual_cost_micros' => 1200,
    ]);
    expect($res['spent_micros'])->toBe(1200)
        ->and($budget->currentSpend('ws-budget-test'))->toBe(1200);
});

it('enforces context preconditions (409 STALE_CONTEXT), evidence validation (422), and prospective memory gate', function () {
    $user = User::factory()->create();
    $workspace = Workspace::factory()->create([
        'user_id' => $user->id,
        'goodform_brand_profile' => '# V2 Profile',
    ]);

    expect(fn () => ContextPreconditionGuard::assertFresh($workspace, expectedBrandHash: hash('sha256', '# V1 Profile')))
        ->toThrow(StaleContextException::class);

    expect(fn () => ContextPreconditionGuard::assertValidEvidenceIds(['post:unknown'], ['post:1' => ['channel_id' => 'ch-1']]))
        ->toThrow(ValidationException::class);

    expect(fn () => ProspectiveMemoryGate::validate([
        'retrospective' => true,
        'source_experiment_id' => 'exp-1',
        'sample_size' => 5,
        'confidence_score' => 0.8,
        'ttl_days' => 30,
    ]))->toThrow(ValidationException::class);

    expect(fn () => ProspectiveMemoryGate::validate([
        'retrospective' => false,
        'source_experiment_id' => 'exp-1',
        'sample_size' => 2,
        'confidence_score' => 0.8,
        'ttl_days' => 30,
    ]))->toThrow(ValidationException::class);

    $valid = ProspectiveMemoryGate::validate([
        'retrospective' => false,
        'source_experiment_id' => 'exp-1',
        'sample_size' => 4,
        'confidence_score' => 0.85,
        'ttl_days' => 60,
    ]);
    expect($valid['sample_size'])->toBe(4);
});

it('suppresses agent-originated and deep-hop triggers and caps auto revisions at 2', function () {
    $userRoot = CausalEnvelope::root('user');
    expect($userRoot->shouldSuppressTrigger())->toBeFalse()
        ->and($userRoot->shouldSuppressTrigger(['X-Goodform-Origin-Run-Id' => 'run-1']))->toBeTrue();

    $agentHop = $userRoot->nextHop('evt-1', 'agent', 'run-1');
    expect($agentHop->shouldSuppressTrigger())->toBeTrue();

    expect(CausalEnvelope::canAutoRevise(0, true))->toBeTrue()
        ->and(CausalEnvelope::canAutoRevise(2, true))->toBeFalse()
        ->and(CausalEnvelope::canAutoRevise(0, false))->toBeFalse();

    $ollama = new OllamaAdapter;
    $payload = $ollama->buildChatPayload('qwen3.5:9b', [['role' => 'user', 'content' => 'hi']], structuredFormat: true);
    expect($payload['think'])->toBe('low')
        ->and($payload['options']['num_ctx'])->toBe(OllamaAdapter::DEFAULT_NUM_CTX);
});
