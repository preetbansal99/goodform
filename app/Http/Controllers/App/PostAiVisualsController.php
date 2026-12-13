<?php

declare(strict_types=1);

namespace App\Http\Controllers\App;

use App\Actions\Goodform\BrandProfile;
use App\Actions\Goodform\GenerateSlideImages;
use App\Exceptions\ChatGptPlanException;
use App\Http\Requests\App\Ai\GeneratePostVisualsRequest;
use App\Services\ChatGptPlan;
use Illuminate\Http\JsonResponse;
use Illuminate\Support\Facades\Gate;
use Symfony\Component\HttpFoundation\Response;

class PostAiVisualsController extends Controller
{
    public function __invoke(
        GeneratePostVisualsRequest $request,
        ChatGptPlan $chatgpt,
        GenerateSlideImages $generator,
    ): JsonResponse {
        $workspace = $request->user()->currentWorkspace;

        $this->authorize('createPost', $workspace);

        $gate = Gate::inspect('useAi', $workspace->account);
        if ($gate->denied()) {
            return response()->json(['message' => $gate->message()], Response::HTTP_PAYMENT_REQUIRED);
        }

        $connection = null;
        if (ChatGptPlan::available()) {
            $candidate = $chatgpt->connection($workspace->id, $request->user()->id);
            if ($candidate?->canGenerate()) {
                if (! $candidate->allows('writing')) {
                    $request->validate(
                        ['chatgpt_consent' => ['accepted']],
                        ['chatgpt_consent.accepted' => __('posts.composer.assistant_chatgpt_consent_required')],
                    );
                }
                $connection = $candidate;
            }
        }

        $brand = BrandProfile::read($workspace);

        try {
            $result = $generator->generateForPost(
                concept: $request->resolvedConcept(),
                vibe: $request->resolvedVibe(),
                aspectRatio: $request->resolvedAspectRatio(),
                count: $request->resolvedCount(),
                connection: $connection,
                brandMarkdown: $brand['markdown'],
            );
        } catch (ChatGptPlanException $exception) {
            return response()->json(['message' => $exception->getMessage()], match ($exception->getCode()) {
                401 => Response::HTTP_CONFLICT,
                403 => Response::HTTP_FORBIDDEN,
                429 => Response::HTTP_TOO_MANY_REQUESTS,
                default => Response::HTTP_BAD_GATEWAY,
            });
        }

        return response()->json($result);
    }
}
