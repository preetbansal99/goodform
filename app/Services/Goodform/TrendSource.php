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
            self::YouTube => $this->usesYouTubeRss()
                ? 'Latest videos from the configured YouTube channel Atom feeds.'
                : 'Most-popular videos in the regional chart supplied by YouTube.',
            self::Twitch => $this->usesTwitchPublicFallback()
                ? 'Public live streams ranked by viewers via Twitch GQL.'
                : 'Live streams ranked by viewers at the time of collection.',
            self::Kick => 'Active livestream sample, oldest first.',
        };
    }

    public function scope(): string
    {
        return match ($this) {
            self::Reddit => 'r/popular',
            self::X => 'WOEID '.config('goodform_trends.x.woeid'),
            self::YouTube => $this->usesYouTubeRss()
                ? 'Channels: '.implode(', ', $this->youtubeChannels())
                : 'Region '.config('goodform_trends.youtube.region'),
            self::Twitch => $this->usesTwitchPublicFallback()
                ? 'All languages (public GQL)'
                : 'All languages',
            self::Kick => 'All languages',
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
            self::YouTube => $this->usesYouTubeApi() || $this->usesYouTubeRss(),
            self::Twitch => $this->usesTwitchApi() || $this->usesTwitchPublicFallback(),
            self::Kick => filled(config('goodform_trends.kick.access_token')),
        };
    }

    public function usesYouTubeApi(): bool
    {
        return filled(config('goodform_trends.youtube.api_key'))
            && preg_match('/^[A-Z]{2}$/D', (string) config('goodform_trends.youtube.region')) === 1;
    }

    /** @return list<string> */
    public function youtubeChannels(): array
    {
        $raw = config('goodform_trends.youtube.channels', []);
        $candidates = is_string($raw) ? explode(',', $raw) : (is_array($raw) ? $raw : []);
        $channels = [];

        foreach ($candidates as $candidate) {
            if (! is_string($candidate)) {
                continue;
            }

            $id = trim($candidate);

            if (preg_match('/^UC[A-Za-z0-9_-]{22}$/D', $id) !== 1) {
                continue;
            }

            if (! in_array($id, $channels, true)) {
                $channels[] = $id;
            }

            if (count($channels) >= 10) {
                break;
            }
        }

        return $channels;
    }

    public function usesYouTubeRss(): bool
    {
        return blank(config('goodform_trends.youtube.api_key'))
            && $this->youtubeChannels() !== [];
    }

    public function usesTwitchApi(): bool
    {
        return filled(config('goodform_trends.twitch.access_token'))
            && filled(config('goodform_trends.twitch.client_id'));
    }

    public function usesTwitchPublicFallback(): bool
    {
        return blank(config('goodform_trends.twitch.access_token'))
            && (bool) config('goodform_trends.twitch.public_fallback', false)
            && filled(config('goodform_trends.twitch.gql_client_id'));
    }
}
