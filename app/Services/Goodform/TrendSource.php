<?php

declare(strict_types=1);

namespace App\Services\Goodform;

enum TrendSource: string
{
    case Reddit = 'reddit';
    case X = 'x';
    case YouTube = 'youtube';
    case Twitch = 'twitch';
    case Kick = 'kick';

    public function label(): string
    {
        return match ($this) {
            self::Reddit => 'Reddit',
            self::X => 'X',
            self::YouTube => 'YouTube',
            self::Twitch => 'Twitch',
            self::Kick => 'Kick',
        };
    }

    public function method(): string
    {
        return match ($this) {
            self::Reddit => 'Hot discussions ranked by a sample-relative score from votes, comments and post age.',
            self::X => 'Topics returned by X for the selected location.',
            self::YouTube => 'Most-popular videos in the regional chart supplied by YouTube.',
            self::Twitch => 'Live streams ranked by viewers at the time of collection.',
            self::Kick => 'Active livestream sample, oldest first.',
        };
    }

    public function scope(): string
    {
        return match ($this) {
            self::Reddit => 'r/popular',
            self::X => 'WOEID '.config('goodform_trends.x.woeid'),
            self::YouTube => 'Region '.config('goodform_trends.youtube.region'),
            self::Twitch, self::Kick => 'All languages',
        };
    }

    public function isConfigured(): bool
    {
        return match ($this) {
            self::Reddit => filled(config('goodform_trends.reddit.user_agent'))
                && (filled(config('goodform_trends.reddit.access_token'))
                    || (filled(config('goodform_trends.reddit.client_id')) && filled(config('goodform_trends.reddit.refresh_token')))),
            self::X => filled(config('goodform_trends.x.bearer_token'))
                && preg_match('/^[0-9]{1,10}$/D', config('goodform_trends.x.woeid')) === 1
                && (int) config('goodform_trends.x.woeid') <= 2147483647,
            self::YouTube => filled(config('goodform_trends.youtube.api_key'))
                && preg_match('/^[A-Z]{2}$/D', config('goodform_trends.youtube.region')) === 1,
            self::Twitch => filled(config('goodform_trends.twitch.access_token')) && filled(config('goodform_trends.twitch.client_id')),
            self::Kick => filled(config('goodform_trends.kick.access_token')),
        };
    }
}
