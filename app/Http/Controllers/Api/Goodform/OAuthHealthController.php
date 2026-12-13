<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\Goodform;

use App\Enums\SocialAccount\Status as SocialAccountStatus;
use App\Http\Controllers\Api\Controller;
use App\Models\OAuthReauthToken;
use App\Models\SocialAccount;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Str;

class OAuthHealthController extends Controller
{
    public function status(Request $request): JsonResponse
    {
        $workspace = $request->user()->currentWorkspace;
        $this->authorize('view', $workspace);

        $hours = max(1, min(720, (int) $request->integer('hours', 72)));
        $threshold = now()->addHours($hours);

        $accounts = SocialAccount::query()
            ->where('workspace_id', $workspace->id)
            ->get();

        $atRisk = $accounts->filter(static function (SocialAccount $account) use ($threshold): bool {
            return $account->disconnected_at !== null
                || $account->status === SocialAccountStatus::Disconnected
                || ($account->token_expires_at !== null && $account->token_expires_at->lte($threshold));
        })->values()->map(static fn (SocialAccount $account): array => [
            'id' => $account->id,
            'platform' => $account->platform?->value,
            'username' => $account->username,
            'status' => $account->disconnected_at !== null ? 'disconnected' : 'expiring_soon',
            'token_expires_at' => $account->token_expires_at?->toIso8601String(),
        ])->all();

        return response()->json([
            'data' => [
                'total_accounts' => $accounts->count(),
                'at_risk_count' => count($atRisk),
                'threshold_hours' => $hours,
                'at_risk' => $atRisk,
            ],
        ]);
    }

    public function issueReauthLink(Request $request, SocialAccount $account): JsonResponse
    {
        $workspace = $request->user()->currentWorkspace;
        $this->authorize('update', $workspace);
        abort_unless($account->workspace_id === $workspace->id, 404);

        $validated = $request->validate([
            'recipient_email' => ['nullable', 'email', 'max:191'],
            'ttl_hours' => ['nullable', 'integer', 'min:1', 'max:168'],
        ]);

        $plainToken = Str::random(48);
        $record = OAuthReauthToken::create([
            'workspace_id' => $workspace->id,
            'social_account_id' => $account->id,
            'created_by' => $request->user()->id,
            'token_hash' => hash('sha256', $plainToken),
            'recipient_email' => $validated['recipient_email'] ?? null,
            'expires_at' => now()->addHours((int) ($validated['ttl_hours'] ?? 48)),
        ]);

        return response()->json([
            'data' => [
                'token_id' => $record->id,
                'reauth_token' => $plainToken,
                'reauth_url' => url("/api/v1/goodform/oauth-reauth/{$plainToken}"),
                'expires_at' => $record->expires_at->toIso8601String(),
            ],
        ], 201);
    }

    public function inspectReauthLink(string $token): JsonResponse
    {
        $record = OAuthReauthToken::query()
            ->with('socialAccount')
            ->where('token_hash', hash('sha256', $token))
            ->first();

        if ($record === null || ! $record->isUsable()) {
            abort(404, 'Re-authentication link is invalid or expired.');
        }

        return response()->json([
            'data' => [
                'social_account_id' => $record->social_account_id,
                'platform' => $record->socialAccount?->platform?->value,
                'username' => $record->socialAccount?->username,
                'expires_at' => $record->expires_at->toIso8601String(),
                'ready_for_oauth_redirect' => true,
            ],
        ]);
    }
}
