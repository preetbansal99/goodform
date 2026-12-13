<?php

declare(strict_types=1);

namespace App\Ai\Agents;

use Illuminate\Contracts\JsonSchema\JsonSchema;
use Laravel\Ai\Attributes\MaxTokens;
use Laravel\Ai\Contracts\Agent;
use Laravel\Ai\Contracts\HasStructuredOutput;
use Laravel\Ai\Promptable;

#[MaxTokens(4500)]
class GoodformStrategist implements Agent, HasStructuredOutput
{
    use Promptable;

    public function __construct(private readonly array $evidenceIds = []) {}

    public function instructions(): string
    {
        return view('prompts.goodform.strategy')->render();
    }

    /** @return array<string, mixed> */
    public function schema(JsonSchema $schema): array
    {
        return [
            'candidates' => $schema->array()->min(3)->max(3)->items($schema->object(fn (JsonSchema $candidate): array => [
                'id' => $candidate->string()->enum(['A', 'B', 'C'])->required(),
                'title' => $candidate->string()->required(),
                'hook' => $candidate->string()->required(),
                'audience_value' => $candidate->string()->required(),
                'outline' => $candidate->array()->min(1)->max(8)->items($candidate->string())->required(),
                'publishable_text' => $candidate->string()->required(),
                'evidence_ids' => $candidate->array()->items($this->evidenceIds ? $candidate->string()->enum($this->evidenceIds) : $candidate->string())->max(8)->required(),
                'hypothesis' => $candidate->string()->required(),
                'why_this_creator' => $candidate->string()->required(),
                'production_plan' => $candidate->string()->required(),
                'experiment' => $candidate->object(fn (JsonSchema $experiment): array => [
                    'change' => $experiment->string()->required(),
                    'primary_metric' => $experiment->string()->enum(['views', 'engagement_rate', 'retention'])->required(),
                    'window_hours' => $experiment->integer()->enum([24, 48, 168])->required(),
                    'comparison' => $experiment->string()->required(),
                    'confounders' => $experiment->array()->items($experiment->string())->required(),
                ])->withoutAdditionalProperties()->required(),
                'limitations' => $candidate->array()->items($candidate->string())->required(),
            ])->withoutAdditionalProperties())->required(),
            'selected_id' => $schema->string()->enum(['A', 'B', 'C'])->required(),
            'selection_reason' => $schema->string()->required(),
            'missing_data' => $schema->array()->items($schema->string())->required(),
        ];
    }
}
