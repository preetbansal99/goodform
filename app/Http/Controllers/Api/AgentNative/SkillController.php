<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\AgentNative;

use App\AgentNative\SkillRegistry;
use App\Http\Controllers\Api\Controller;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

final class SkillController extends Controller
{
    public function index(Request $request, SkillRegistry $skills): JsonResponse
    {
        $workspace = $request->user()->currentWorkspace;
        $this->authorize('view', $workspace);

        $goal = $request->query('goal');
        $items = is_string($goal) && trim($goal) !== ''
            ? $skills->matchForGoal($goal)
            : $skills->all();

        return response()->json([
            'data' => $items,
        ]);
    }

    public function show(Request $request, string $skill, SkillRegistry $skills): JsonResponse
    {
        $workspace = $request->user()->currentWorkspace;
        $this->authorize('view', $workspace);

        $found = $skills->find($skill);
        if ($found === null) {
            return response()->json([
                'message' => sprintf('Skill [%s] not found.', $skill),
            ], 404);
        }

        return response()->json([
            'data' => $found,
        ]);
    }
}
