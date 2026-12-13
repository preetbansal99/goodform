<?php

declare(strict_types=1);

namespace App\Http\Controllers\App;

use App\Actions\Analytics\RefreshInstagramHistory;
use App\Enums\SocialAccount\Platform;
use App\Http\Controllers\Controller;
use App\Models\SocialAccount;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class GoodformInstagramHistoryController extends Controller
{
    public function show(Request $request, string $channel, RefreshInstagramHistory $history): JsonResponse
    {
        return response()->json($history->status($this->channel($request, $channel)));
    }

    public function store(Request $request, string $channel, RefreshInstagramHistory $history): JsonResponse
    {
        $request->validate(['manual' => ['sometimes', 'boolean']]);
        $account = $this->channel($request, $channel);
        $history->dispatch($account, $request->boolean('manual'));

        return response()->json($history->status($account->refresh()));
    }

    private function channel(Request $request, string $id): SocialAccount
    {
        $workspace = $request->user()->currentWorkspace;
        $this->authorize('view', $workspace);

        return $workspace->socialAccounts()->connected()
            ->whereIn('platform', [Platform::Instagram, Platform::InstagramFacebook])
            ->with(['analyticsSyncStates', 'workspace.account.subscriptions'])->findOrFail($id);
    }
}
