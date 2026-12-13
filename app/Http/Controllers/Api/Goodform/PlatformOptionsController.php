<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\Goodform;

use App\Http\Controllers\Api\Controller;
use App\Models\Post;
use App\Support\PlatformNativeOptions;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class PlatformOptionsController extends Controller
{
    public function validateOptions(Request $request): JsonResponse
    {
        $workspace = $request->user()->currentWorkspace;
        $this->authorize('view', $workspace);

        $validated = $request->validate([
            'platform' => ['required', 'string', 'max:32'],
            'options' => ['required', 'array'],
            'content' => ['nullable', 'string', 'max:10000'],
        ]);

        return response()->json([
            'data' => PlatformNativeOptions::validateAndNormalize(
                platform: $validated['platform'],
                options: $validated['options'],
                content: (string) ($validated['content'] ?? ''),
            ),
        ]);
    }

    public function instagramGrid(Request $request): JsonResponse
    {
        $workspace = $request->user()->currentWorkspace;
        $this->authorize('view', $workspace);

        $posts = Post::query()
            ->where('workspace_id', $workspace->id)
            ->where('platform', 'instagram')
            ->orderByDesc('scheduled_at')
            ->orderByDesc('created_at')
            ->limit(18)
            ->get(['id', 'content', 'status', 'scheduled_at', 'published_at', 'meta']);

        return response()->json([
            'data' => [
                'aspect_ratio' => '3:4',
                'posts' => $posts,
            ],
        ]);
    }
}
