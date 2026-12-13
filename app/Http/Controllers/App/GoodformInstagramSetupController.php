<?php

declare(strict_types=1);

namespace App\Http\Controllers\App;

use App\Enums\SocialAccount\Platform;
use App\Exceptions\SocialAccount\ConnectFlowException;
use App\Http\Controllers\Controller;
use App\Models\Workspace;
use App\Services\Social\Meta\InstagramUnifiedLogin;
use App\Support\GoodformMacPilot;
use App\Support\Social\PendingConnection;
use Illuminate\Http\Request;
use Inertia\Inertia;
use Symfony\Component\HttpFoundation\Response;

class GoodformInstagramSetupController extends Controller
{
    public function edit(Request $request, Workspace $workspace): Response
    {
        $this->ensureOwner($request, $workspace);

        return Inertia::render('goodform/InstagramSetup', [
            'workspaceId' => $workspace->id,
            'configured' => GoodformMacPilot::instagramConfigured($workspace),
            'redirectUrl' => route('app.social.instagram.callback'),
            'connectUrl' => route('app.social.instagram.connect', [...$this->connectParameters($request, $workspace), 'login' => 'legacy']),
            'unifiedConfigured' => GoodformMacPilot::instagramUnifiedConfigured($workspace),
            'unifiedRedirectUrl' => InstagramUnifiedLogin::redirectUrl(),
            'unifiedConnectUrl' => route('app.social.instagram.connect', [...$this->connectParameters($request, $workspace), 'login' => 'unified']),
        ])->toResponse($request)->header('Cache-Control', 'no-store');
    }

    public function update(Request $request, Workspace $workspace): Response
    {
        $this->ensureOwner($request, $workspace);

        $credentials = $request->validate([
            'client_id' => ['required', 'string', 'max:64', 'regex:/\A[0-9]+\z/'],
            'client_secret' => ['required', 'string', 'max:255', 'regex:/\A[[:graph:]]+\z/'],
        ]);

        $workspace->forceFill(['goodform_instagram_credentials' => $credentials])->save();

        return response()->noContent(headers: ['Cache-Control' => 'no-store']);
    }

    public function updateUnified(Request $request, Workspace $workspace): Response
    {
        $this->ensureOwner($request, $workspace);

        $credentials = $request->validate([
            'client_id' => ['required', 'string', 'max:64', 'regex:/\A[0-9]+\z/'],
            'client_secret' => ['required', 'string', 'max:255', 'regex:/\A[[:graph:]]+\z/'],
            'config_id' => ['required', 'string', 'max:64', 'regex:/\A[0-9]+\z/'],
        ]);

        $workspace->forceFill(['goodform_instagram_unified_credentials' => $credentials])->save();

        return response()->noContent(headers: ['Cache-Control' => 'no-store']);
    }

    /** @return array{reconnect?: string, return_to?: string} */
    private function connectParameters(Request $request, Workspace $workspace): array
    {
        if (! $request->boolean('resume')) {
            return [];
        }

        $pending = PendingConnection::current();
        if ($pending?->platform() !== Platform::Instagram || $pending->workspaceId() !== $workspace->id
            || $pending->failure() !== ConnectFlowException::INSTAGRAM_SETUP_REQUIRED) {
            return [];
        }

        return array_filter(['reconnect' => $pending->reconnectId(), 'return_to' => $pending->returnPath()]);
    }

    private function ensureOwner(Request $request, Workspace $workspace): void
    {
        abort_unless(GoodformMacPilot::isLocal($request), 404);
        abort_unless(GoodformMacPilot::canConfigureInstagram($request, $workspace), 403);
    }
}
