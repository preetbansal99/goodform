<?php

declare(strict_types=1);

return [
    'enabled' => (bool) env('GOODFORM_MAC_PILOT', false),
    'instagram_unified_graph' => 'https://graph.facebook.com/v27.0',
    'instagram_unified_redirect' => 'https://127.0.0.1:8947/accounts/instagram/callback',
];
