<?php

declare(strict_types=1);

namespace App\Http\Middleware\App;

use App\Models\Invite;
use App\Support\GoodformMacPilot;
use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;

class EnsureRegistrationEnabled
{
    public function handle(Request $request, Closure $next): mixed
    {
        if (! config('trypost.self_hosted')) {
            return $next($request);
        }

        if (GoodformMacPilot::needsOwner($request)) {
            return Cache::lock('goodform:local-owner-setup', 30)->block(5, function () use ($request, $next): mixed {
                abort_unless(GoodformMacPilot::needsOwner($request), 404);
                $request->attributes->set('goodform_local_setup', true);

                return $next($request);
            });
        }

        // `query` covers the GET form; `input` covers the invite field posted
        // with the registration form (a hidden input, not a query param).
        $inviteId = $request->query('invite') ?? $request->input('invite') ?? $request->session()->get('pending_invite_id');

        if (is_string($inviteId) && Invite::fromId($inviteId) !== null) {
            $request->session()->put('pending_invite_id', $inviteId);

            return $next($request);
        }

        throw new NotFoundHttpException;
    }
}
