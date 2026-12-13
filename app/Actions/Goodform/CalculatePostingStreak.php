<?php

declare(strict_types=1);

namespace App\Actions\Goodform;

use App\Models\Post;
use App\Models\Workspace;
use Carbon\Carbon;

final class CalculatePostingStreak
{
    /**
     * Calculate current daily posting streak, longest streak, and 7-day cadence for a workspace.
     *
     * @return array{current_streak_days: int, longest_streak_days: int, posts_last_7_days: int, last_published_date: ?string}
     */
    public function handle(Workspace $workspace, string $timezone = 'UTC'): array
    {
        $dates = Post::query()
            ->where('workspace_id', $workspace->id)
            ->whereNotNull('published_at')
            ->orderByDesc('published_at')
            ->limit(365)
            ->pluck('published_at')
            ->map(static fn ($dt): string => Carbon::parse($dt)->setTimezone($timezone)->toDateString())
            ->unique()
            ->values()
            ->all();

        if ($dates === []) {
            return [
                'current_streak_days' => 0,
                'longest_streak_days' => 0,
                'posts_last_7_days' => 0,
                'last_published_date' => null,
            ];
        }

        $today = now($timezone)->toDateString();
        $yesterday = now($timezone)->subDay()->toDateString();

        $currentStreak = 0;
        if ($dates[0] === $today || $dates[0] === $yesterday) {
            $cursor = Carbon::parse($dates[0], $timezone);
            foreach ($dates as $dateStr) {
                if ($dateStr === $cursor->toDateString()) {
                    $currentStreak++;
                    $cursor->subDay();
                } else {
                    break;
                }
            }
        }

        $longest = 1;
        $run = 1;
        for ($i = 1, $len = count($dates); $i < $len; $i++) {
            $prev = Carbon::parse($dates[$i - 1], $timezone);
            $curr = Carbon::parse($dates[$i], $timezone);
            if ($curr->diffInDays($prev) === 1.0) {
                $run++;
                $longest = max($longest, $run);
            } else {
                $run = 1;
            }
        }

        $sevenDaysAgo = now($timezone)->subDays(7);
        $postsLast7 = Post::query()
            ->where('workspace_id', $workspace->id)
            ->whereNotNull('published_at')
            ->where('published_at', '>=', $sevenDaysAgo)
            ->count();

        return [
            'current_streak_days' => $currentStreak,
            'longest_streak_days' => $longest,
            'posts_last_7_days' => $postsLast7,
            'last_published_date' => $dates[0],
        ];
    }
}
