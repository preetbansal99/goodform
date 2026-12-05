<?php

declare(strict_types=1);

namespace App\Http\Middleware\App;

use App\Models\Media;
use App\Support\GoodformMacPilot;
use Closure;
use Illuminate\Cookie\Middleware\EncryptCookies;
use Illuminate\Http\Request;
use Illuminate\Pipeline\Pipeline;
use Illuminate\Session\Middleware\StartSession;
use Illuminate\Support\Facades\Storage;
use Symfony\Component\HttpFoundation\Response;

class LocalMediaPreview
{
    public function handle(Request $request, Closure $next): Response
    {
        if (! GoodformMacPilot::isLocal($request) || $request->query->has('signature') || $request->query->has('upload')) {
            return $next($request);
        }

        return app(Pipeline::class)->send($request)->through([EncryptCookies::class, StartSession::class])
            ->then(fn (Request $request): Response => $this->preview($request));
    }

    private function preview(Request $request): Response
    {
        $user = $request->user();
        $workspace = $user?->currentWorkspace;
        abort_unless($workspace && $user->can('view', $workspace), 404);

        $path = $request->route('path');
        $media = Media::query()->with('post')->where('workspace_id', $workspace->id)->where('path', $path)->firstOrFail();
        abort_if($media->post && $user->cannot('view', $media->post), 404);

        $disk = Storage::disk('local');
        abort_unless($disk->exists($media->path), 404);

        return response()->file($disk->path($media->path), [
            'Content-Type' => $media->mime_type ?: 'application/octet-stream',
            'Cache-Control' => 'private, no-store',
            'Content-Security-Policy' => "default-src 'none'; sandbox",
            'X-Content-Type-Options' => 'nosniff',
        ]);
    }
}
