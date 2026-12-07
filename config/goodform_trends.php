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
        'channels' => array_values(array_filter(array_map('trim', explode(',', (string) env('GOODFORM_YOUTUBE_CHANNELS', ''))))),
        'feed_url' => ConfigEnvironment::baseUrl('GOODFORM_YOUTUBE_FEED_URL', 'https://www.youtube.com/feeds/videos.xml'),
    ],
    'twitch' => [
        'api' => ConfigEnvironment::baseUrl('GOODFORM_TWITCH_API', 'https://api.twitch.tv/helix'),
        'access_token' => env('GOODFORM_TWITCH_ACCESS_TOKEN'),
        'client_id' => env('GOODFORM_TWITCH_CLIENT_ID'),
        'public_fallback' => (bool) env('GOODFORM_TWITCH_PUBLIC_FALLBACK', false),
        'gql_api' => ConfigEnvironment::baseUrl('GOODFORM_TWITCH_GQL_API', 'https://gql.twitch.tv/gql'),
        'gql_client_id' => env('GOODFORM_TWITCH_GQL_CLIENT_ID', 'kimne78kx3ncx6brgo4mv6wki5h1ko'),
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
