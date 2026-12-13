<?php

declare(strict_types=1);

namespace App\Http\Controllers\App;

use App\Actions\Goodform\LintPostVoice;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class PostAiLintController extends Controller
{
    public function __invoke(Request $request, LintPostVoice $linter): JsonResponse
    {
        $workspace = $request->user()->currentWorkspace;
        $this->authorize('createPost', $workspace);

        $validated = $request->validate([
            'content' => ['required', 'string', 'max:10000'],
            'platform' => ['nullable', 'string', 'max:50'],
            'limit' => ['nullable', 'integer', 'min:1', 'max:20000'],
        ]);

        return response()->json($linter->lint(
            workspace: $workspace,
            content: $validated['content'],
            platform: $validated['platform'] ?? null,
            limit: isset($validated['limit']) ? (int) $validated['limit'] : null,
        ));
    }
}
