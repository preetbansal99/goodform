<?php

declare(strict_types=1);

namespace App\Ai\Agents;

use Illuminate\Contracts\JsonSchema\JsonSchema;
use Laravel\Ai\Contracts\HasStructuredOutput;

final class StructuredPostWritingAssistant extends PostWritingAssistant implements HasStructuredOutput
{
    /** @return array<string, mixed> */
    public function schema(JsonSchema $schema): array
    {
        return ['content' => $schema->string()->required()];
    }
}
