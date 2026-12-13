<?php

declare(strict_types=1);

namespace App\Actions\Goodform;

use App\Actions\Analytics\BuildGoodformLearning;
use App\Enums\Analytics\PublicationContentType;
use App\Models\AgentRun;

final class SpecialistBrief
{
    public const TASKS = [
        'brain_strategist' => 'Recommend one specific next post. Give the opening, production steps, supporting observation, hypothesis and measurement window.',
        'draft_assistant' => 'Write a finished, publishable caption in the brand voice. Body must contain only the caption. Keep evidence and internal reasoning out of the copy. Avoid invented first-person claims.',
        'audience_analyst' => 'Compare response patterns in the available posts. Cite dates and observed metrics, explain uncertainty and propose a test. Never infer demographics from engagement.',
        'trend_researcher' => 'Choose the closest relevant fresh trend and give the exact supplied title, URL, observation date and a distinct local angle. If none is relevant say so. Never invent popularity or metrics.',
    ];

    public static function context(AgentRun $run, bool $includeWorkspace): array
    {
        $workspace = $run->workspace;
        $context = [];
        if (in_array($run->agent_type, ['trend_researcher', 'brain_strategist'], true)) {
            $desk = app(PublicTrendDesk::class);
            $items = $desk->freshEvidence();
            $mentions = $includeWorkspace ? WorkspaceTrendMatches::find($workspace, $items) : [];
            $context['trends'] = collect([...$mentions, ...$items])->unique('id')->take(12)->values()->all();
        }
        if (! $includeWorkspace) {
            return $context;
        }

        if ($run->input['recipe_id'] ?? null) {
            $context['trigger'] = array_intersect_key((array) ($run->input['event_payload'] ?? []), array_flip(['title', 'summary', 'description', 'source', 'trigger_event', 'metric', 'value']));
        }
        $context['brand_profile'] = BrandProfile::read($workspace)['markdown'];
        $channelId = $run->input['channel_id'] ?? null;
        $channels = $workspace->socialAccounts()->connected();
        $channel = $channelId ? $channels->findOrFail($channelId) : $channels->orderBy('id')->first();
        if (! $channel) {
            return $context;
        }

        $context['channel'] = $channel->handle_label;
        [$posts] = BuildBrainContext::collectEvidence($channel);
        [$feed] = BuildBrainContext::collectEvidence($channel, PublicationContentType::Carousel);
        $context['posts'] = collect([...array_slice($feed, 0, 3), ...$posts])->unique('id')->take(8)->values()->all();
        $context['channel_context'] = BuildInstagramAudience::brainEvidence($workspace, $channel);
        foreach (array_unique(array_column($context['posts'], 'content_type')) as $format) {
            $context['measured_experiments'][$format] = app(BuildGoodformLearning::class)->memory($workspace->id, $channel->id, PublicationContentType::from($format));
        }

        return $context;
    }
}
