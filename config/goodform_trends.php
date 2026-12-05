<?php

declare(strict_types=1);

use App\Support\ConfigEnvironment;

return [
    'reddit' => [
        'api' => ConfigEnvironment::baseUrl('GOODFORM_REDDIT_API', 'https://oauth.reddit.com'),
        'oauth' => ConfigEnvironment::baseUrl('GOODFORM_REDDIT_OAUTH', 'https://www.reddit.com'),
        'access_token' => env('GOODFORM_REDDIT_ACCESS_TOKEN'),
        'user_agent' => env('GOODFORM_REDDIT_USER_AGENT'),
        'client_id' => env('GOODFORM_REDDIT_CLIENT_ID'),
        'client_secret' => env('GOODFORM_REDDIT_CLIENT_SECRET'),
        'refresh_token' => env('GOODFORM_REDDIT_REFRESH_TOKEN'),
    ],
    'youtube' => [
        'api_key' => env('GOODFORM_YOUTUBE_API_KEY'),
        'region' => strtoupper((string) env('GOODFORM_TREND_REGION', 'US')),
    ],
    'twitch' => [
        'api' => ConfigEnvironment::baseUrl('GOODFORM_TWITCH_API', 'https://api.twitch.tv/helix'),
        'access_token' => env('GOODFORM_TWITCH_ACCESS_TOKEN'),
        'client_id' => env('GOODFORM_TWITCH_CLIENT_ID'),
    ],
    'kick' => [
        'api' => ConfigEnvironment::baseUrl('GOODFORM_KICK_API', 'https://api.kick.com/public/v2'),
        'access_token' => env('GOODFORM_KICK_ACCESS_TOKEN'),
    ],
    'x' => [
        'bearer_token' => env('GOODFORM_X_BEARER_TOKEN'),
        'woeid' => (string) env('GOODFORM_TREND_WOEID', '1'),
    ],
];
