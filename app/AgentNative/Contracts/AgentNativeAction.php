<?php

declare(strict_types=1);

namespace App\AgentNative\Contracts;

use App\AgentNative\ActionContext;
use App\AgentNative\ActionPrivacy;

interface AgentNativeAction
{
    /**
     * Kebab-case action identifier (e.g. "get-brand-profile").
     */
    public function name(): string;

    public function description(): string;

    /**
     * HTTP method: GET, POST, PUT, or DELETE.
     */
    public function httpMethod(): string;

    /**
     * Workspace policy ability (e.g. "view", "update", "createPost").
     */
    public function ability(): string;

    public function privacy(): ActionPrivacy;

    /**
     * JSON Schema definition for action input.
     *
     * @return array<string, mixed>
     */
    public function schema(): array;

    /**
     * Laravel validation rules for action input.
     *
     * @return array<string, mixed>
     */
    public function validationRules(): array;

    /**
     * @param  array<string, mixed>  $input
     * @return array<string, mixed>
     */
    public function run(array $input, ActionContext $context): array;
}
