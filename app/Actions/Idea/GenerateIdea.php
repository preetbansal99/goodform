<?php

declare(strict_types=1);

namespace App\Actions\Idea;

use App\Ai\Agents\IdeaGenerator;
use App\Models\GoodformChatGptConnection;
use App\Models\User;
use App\Services\ChatGptPlan;
use App\Support\AiPromptRules;
use Illuminate\Support\Str;

class GenerateIdea
{
    /**
     * @param  array<string, mixed>  $context
     * @return array<string, mixed>|null
     */
    public static function execute(
        User $user,
        string $business,
        string $audience,
        ?string $notes,
        ?GoodformChatGptConnection $connection = null,
        array $context = [],
        ?string $task = null,
    ): ?array {
        $posts = collect($context['posts'] ?? [])->keyBy('id');
        $agent = new IdeaGenerator($user->locale, $business, $audience, $notes, $posts->isNotEmpty(), $task);
        $prompt = $task ?? 'Suggest one content idea.';
        if ($context !== []) {
            $prompt .= "\nWorkspace reference data:\n".json_encode($context, JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
        }
        $response = $connection === null
            ? $agent->prompt($prompt)
            : app(ChatGptPlan::class)->generate(
                $connection,
                $connection->registration['client_id'],
                $connection->registration['model'],
                $agent,
                'goodform_content_idea',
                $prompt,
            );

        $title = data_get($response, 'title');
        $body = data_get($response, 'body');

        if (! is_string($title) || trim($title) === '' || ! is_string($body)) {
            return null;
        }

        $sources = [];
        if ($posts->isNotEmpty()) {
            $ids = data_get($response, 'evidence_ids');
            if (! is_array($ids) || ! array_is_list($ids) || $ids === [] || count($ids) > 8) {
                return null;
            }
            foreach ($ids as $id) {
                if (! is_string($id) || ! $posts->has($id)) {
                    return null;
                }
                $sources[$id] = $posts->get($id);
            }
        }

        return [
            ...($sources === [] ? [] : ['sources' => array_values($sources)]),
            'title' => Str::substr(trim($title), 0, 255),
            'body' => Str::substr(trim($body), 0, AiPromptRules::PROMPT_MAX_LENGTH),
        ];
    }
}
