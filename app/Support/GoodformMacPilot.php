<?php

declare(strict_types=1);

namespace App\Support;

use App\Models\User;
use App\Models\Workspace;
use Illuminate\Http\Request;

class GoodformMacPilot
{
    public static function isLocal(Request $request): bool
    {
        return config('goodform_pilot.enabled') && config('trypost.self_hosted')
            && $request->getScheme() === 'http' && $request->getHost() === '127.0.0.1'
            && $request->ip() === '127.0.0.1';
    }

    public static function needsOwner(Request $request): bool
    {
        return self::isLocal($request) && User::query()->doesntExist();
    }

    public static function canConfigureInstagram(Request $request, Workspace $workspace): bool
    {
        $user = $request->user();

        return self::isLocal($request)
            && $user !== null
            && $user->current_workspace_id === $workspace->id
            && $user->ownsAccountOf($workspace);
    }

    public static function instagramConfigured(Workspace $workspace): bool
    {
        $credentials = $workspace->goodform_instagram_credentials;

        return (filled(data_get($credentials, 'client_id')) && filled(data_get($credentials, 'client_secret')))
            || (filled(config('services.instagram.client_id')) && filled(config('services.instagram.client_secret')));
    }

    public static function instagramUnifiedConfigured(Workspace $workspace): bool
    {
        $credentials = $workspace->goodform_instagram_unified_credentials;

        return filled(data_get($credentials, 'client_id'))
            && filled(data_get($credentials, 'client_secret'))
            && filled(data_get($credentials, 'config_id'));
    }
}
