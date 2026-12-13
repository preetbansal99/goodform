<?php

declare(strict_types=1);

namespace App\AgentNative;

use Illuminate\Support\Str;

final class SkillRegistry
{
    /**
     * @return list<array{
     *     name: string,
     *     description: string,
     *     triggers: list<string>,
     *     body: string,
     *     path: string,
     * }>
     */
    public function all(): array
    {
        $pattern = base_path('.agents/skills/*.md');
        $files = glob($pattern) ?: [];
        sort($files);

        $skills = [];
        foreach ($files as $file) {
            $raw = file_get_contents($file);
            if ($raw === false) {
                continue;
            }

            $parsed = $this->parseSkillMarkdown($raw, $file);
            $skills[] = $parsed;
        }

        return $skills;
    }

    /**
     * @return array{
     *     name: string,
     *     description: string,
     *     triggers: list<string>,
     *     body: string,
     *     path: string,
     * }|null
     */
    public function find(string $name): ?array
    {
        $target = Str::lower(trim($name));

        foreach ($this->all() as $skill) {
            if (Str::lower($skill['name']) === $target) {
                return $skill;
            }
        }

        return null;
    }

    /**
     * @return list<array{
     *     name: string,
     *     description: string,
     *     triggers: list<string>,
     *     body: string,
     *     path: string,
     * }>
     */
    public function matchForGoal(string $goal): array
    {
        $needle = Str::lower(trim($goal));
        if ($needle === '') {
            return $this->all();
        }

        $matched = [];
        foreach ($this->all() as $skill) {
            $haystack = Str::lower($skill['name'].' '.$skill['description'].' '.implode(' ', $skill['triggers']));

            foreach ($skill['triggers'] as $trigger) {
                $t = Str::lower(trim($trigger));
                if ($t !== '' && str_contains($needle, $t)) {
                    $matched[] = $skill;

                    continue 2;
                }
            }

            foreach (preg_split('/\s+/', $needle) ?: [] as $token) {
                if (strlen($token) >= 4 && str_contains($haystack, $token)) {
                    $matched[] = $skill;

                    continue 2;
                }
            }
        }

        return $matched;
    }

    /**
     * @return array{
     *     name: string,
     *     description: string,
     *     triggers: list<string>,
     *     body: string,
     *     path: string,
     * }
     */
    private function parseSkillMarkdown(string $raw, string $file): array
    {
        $fallbackName = pathinfo($file, PATHINFO_FILENAME);
        $name = $fallbackName;
        $description = '';
        $triggers = [];
        $body = trim($raw);

        if (preg_match('/\A---\R(.*?)\R---\R?(.*)\z/s', $raw, $matches) === 1) {
            $frontmatter = $matches[1];
            $body = trim($matches[2]);

            foreach (preg_split('/\R/', $frontmatter) ?: [] as $line) {
                if (preg_match('/^\s*name\s*:\s*(.+)$/', $line, $m) === 1) {
                    $name = trim($m[1], " \t\"'");
                } elseif (preg_match('/^\s*description\s*:\s*(.+)$/', $line, $m) === 1) {
                    $description = trim($m[1], " \t\"'");
                } elseif (preg_match('/^\s*triggers\s*:\s*\[(.*)\]\s*$/', $line, $m) === 1) {
                    $triggers = array_values(array_filter(array_map(
                        static fn (string $v): string => trim($v, " \t\"'"),
                        explode(',', $m[1]),
                    )));
                }
            }
        }

        return [
            'name' => $name,
            'description' => $description,
            'triggers' => $triggers,
            'body' => $body,
            'path' => str_replace(base_path().DIRECTORY_SEPARATOR, '', $file),
        ];
    }
}
