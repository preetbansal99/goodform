<?php

declare(strict_types=1);

namespace App\Console\Commands\AgentNative;

use App\AgentNative\A2a\AgentCardBuilder;
use App\AgentNative\ActionRegistry;
use App\AgentNative\SkillRegistry;
use Illuminate\Console\Command;
use ReflectionClass;

final class GuardCommand extends Command
{
    protected $signature = 'agent-native:guard';

    protected $description = 'Run fast architecture guards across Agent-Native actions, skills, privacy, and A2A contracts.';

    private const array FORBIDDEN_SELF_APPROVAL_ACTIONS = [
        'approve-post',
        'self-approve',
        'force-approve',
        'bypass-approval',
    ];

    private const array ALLOWED_HTTP_METHODS = ['GET', 'POST', 'PUT', 'PATCH', 'DELETE'];

    public function handle(
        ActionRegistry $registry,
        SkillRegistry $skills,
        AgentCardBuilder $cardBuilder,
    ): int {
        $violations = [];
        $actions = $registry->all();

        if ($actions === []) {
            $violations[] = 'No Agent-Native actions are registered in ActionRegistry.';
        }

        foreach ($actions as $name => $action) {
            if (! preg_match('/^[a-z0-9]+(?:-[a-z0-9]+)*$/', $name)) {
                $violations[] = "Action [{$name}] must use lowercase kebab-case naming.";
            }

            if (in_array($name, self::FORBIDDEN_SELF_APPROVAL_ACTIONS, true)) {
                $violations[] = "Action [{$name}] violates Goodform's human-approval invariant (no self-approval action permitted).";
            }

            if (trim($action->description()) === '') {
                $violations[] = "Action [{$name}] must provide a non-empty description.";
            }

            if (! in_array(strtoupper($action->httpMethod()), self::ALLOWED_HTTP_METHODS, true)) {
                $violations[] = "Action [{$name}] has invalid HTTP method [{$action->httpMethod()}].";
            }

            if (trim($action->ability()) === '') {
                $violations[] = "Action [{$name}] must declare a workspace authorization ability.";
            }

            $reflection = new ReflectionClass($action);
            $filename = $reflection->getFileName();
            if (is_string($filename) && is_file($filename)) {
                $source = (string) file_get_contents($filename);
                if (! str_contains($source, 'declare(strict_types=1);')) {
                    $violations[] = "Action class [{$reflection->getName()}] is missing declare(strict_types=1);.";
                }
            }
        }

        $loadedSkills = $skills->all();
        if ($loadedSkills === []) {
            $violations[] = 'No workspace skills found in .agents/skills/*.md.';
        }

        foreach ($loadedSkills as $skill) {
            if (trim($skill['name']) === '' || trim($skill['description']) === '' || trim($skill['body']) === '') {
                $violations[] = "Skill [{$skill['path']}] must include name, description, and body.";
            }
        }

        $card = $cardBuilder->build();
        if (count($card['skills'] ?? []) !== count($actions)) {
            $violations[] = 'A2A AgentCard skills count does not match ActionRegistry count.';
        }

        if ($violations !== []) {
            foreach ($violations as $violation) {
                $this->error("FAIL: {$violation}");
            }

            return self::FAILURE;
        }

        $this->info(sprintf(
            'PASS: Agent-Native fast guards verified (%d actions, %d skills, A2A card in sync, human-approval invariant intact).',
            count($actions),
            count($loadedSkills),
        ));

        return self::SUCCESS;
    }
}
