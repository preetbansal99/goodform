<?php

declare(strict_types=1);

namespace App\AgentNative;

use App\AgentNative\Contracts\AgentNativeAction;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\ValidationException;
use InvalidArgumentException;

final class ActionRegistry
{
    /**
     * @var array<string, AgentNativeAction>
     */
    private array $actions = [];

    public function register(AgentNativeAction $action): void
    {
        $this->actions[$action->name()] = $action;
    }

    public function has(string $name): bool
    {
        return isset($this->actions[$name]);
    }

    public function get(string $name): ?AgentNativeAction
    {
        return $this->actions[$name] ?? null;
    }

    /**
     * @return array<string, AgentNativeAction>
     */
    public function all(): array
    {
        return $this->actions;
    }

    /**
     * Metadata catalog for UI, MCP, A2A, and CLI discovery.
     *
     * @return list<array{
     *     name: string,
     *     description: string,
     *     httpMethod: string,
     *     ability: string,
     *     privacy: array{persistInChatHistory: bool, persistInBrowser: bool, requiresHumanReview: bool},
     *     schema: array<string, mixed>,
     * }>
     */
    public function toCatalog(): array
    {
        return array_values(array_map(
            static fn (AgentNativeAction $action): array => [
                'name' => $action->name(),
                'description' => $action->description(),
                'httpMethod' => $action->httpMethod(),
                'ability' => $action->ability(),
                'privacy' => $action->privacy()->toArray(),
                'schema' => $action->schema(),
            ],
            $this->actions,
        ));
    }

    /**
     * @param  array<string, mixed>  $input
     * @return array<string, mixed>
     *
     * @throws InvalidArgumentException
     * @throws AuthorizationException
     * @throws ValidationException
     */
    public function execute(string $name, array $input, ActionContext $context): array
    {
        $action = $this->get($name);

        if ($action === null) {
            throw new InvalidArgumentException("Agent-native action [{$name}] is not registered.");
        }

        Gate::forUser($context->user)->authorize($action->ability(), $context->workspace);

        /** @var array<string, mixed> $validated */
        $validated = Validator::make($input, $action->validationRules())->validate();

        return $action->run($validated, $context);
    }
}
