<?php

declare(strict_types=1);

$rawPublicUrl = env('GOODFORM_PUBLIC_URL');
$trimmedPublicUrl = is_string($rawPublicUrl) ? rtrim(trim($rawPublicUrl), '/') : '';
$parsedPublicUrl = $trimmedPublicUrl !== '' ? parse_url($trimmedPublicUrl) : false;
$publicUrl = is_array($parsedPublicUrl)
    && ($parsedPublicUrl['scheme'] ?? null) === 'https'
    && filled($parsedPublicUrl['host'] ?? null)
    && filter_var($trimmedPublicUrl, FILTER_VALIDATE_URL) !== false
        ? $trimmedPublicUrl
        : null;

return [
    'enabled' => (bool) env('GOODFORM_MAC_PILOT', false),
    'public_url' => $publicUrl,
    'instagram_unified_graph' => 'https://graph.facebook.com/v27.0',
    'instagram_unified_redirect' => ($publicUrl ?? 'https://127.0.0.1:8947').'/accounts/instagram/callback',
];
