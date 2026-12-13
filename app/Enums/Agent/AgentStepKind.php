<?php

declare(strict_types=1);

namespace App\Enums\Agent;

enum AgentStepKind: string
{
    case Plan = 'plan';
    case ToolCall = 'tool_call';
    case Synthesis = 'synthesis';
    case HumanReviewHandoff = 'human_review_handoff';
}
