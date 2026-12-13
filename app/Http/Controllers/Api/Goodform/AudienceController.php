<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\Goodform;

use App\Actions\Goodform\BuildInstagramAudience;
use App\Http\Controllers\Api\Controller;
use App\Models\SocialAccount;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class AudienceController extends Controller
{
    public function index(Request $request): JsonResponse
    {
        $workspace = $request->user()->currentWorkspace;
        $this->authorize('view', $workspace);

        $validated = $request->validate([
            'channel_id' => ['nullable', 'uuid'],
        ]);

        $channels = BuildInstagramAudience::channels($workspace)->get();

        if (filled($validated['channel_id'] ?? null)) {
            $selected = $channels->firstWhere('id', $validated['channel_id']);
            if (! $selected instanceof SocialAccount) {
                abort(404, 'Instagram channel not found in this workspace.');
            }
        } else {
            $selected = $channels->first();
        }

        return response()->json([
            'data' => [
                'channels' => $channels->map(fn (SocialAccount $channel): array => [
                    'id' => $channel->id,
                    'label' => $channel->handle_label ?: $channel->display_label,
                ])->values()->all(),
                'selected_channel_id' => $selected?->id,
                'audience' => $selected ? BuildInstagramAudience::summary($workspace, $selected) : null,
                'references' => $selected
                    ? BuildInstagramAudience::references($workspace, $selected)
                        ->latest('updated_at')
                        ->orderBy('id')
                        ->get(['id', 'kind', 'label', 'note'])
                        ->toArray()
                    : [],
            ],
        ]);
    }
}
