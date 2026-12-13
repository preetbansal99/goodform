<?php

declare(strict_types=1);

namespace App\Http\Controllers\App;

use App\Actions\Analytics\BuildGoodformLearning;
use App\Actions\Goodform\BuildBrainContext;
use App\Actions\Goodform\BuildInstagramAudience;
use App\Actions\Idea\GenerateIdea;
use App\Enums\Analytics\PublicationContentType;
use App\Exceptions\ChatGptPlanException;
use App\Http\Requests\App\Idea\GenerateIdeaRequest;
use App\Http\Resources\App\GeneratedIdeaResource;
use App\Services\ChatGptPlan;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\RequestException;
use Illuminate\Http\JsonResponse;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\ValidationException;
use Laravel\Ai\Exceptions\AiException;
use Symfony\Component\HttpFoundation\Response;

class IdeaGenerateController extends Controller
{
    public function __invoke(GenerateIdeaRequest $request, ChatGptPlan $chatgpt): GeneratedIdeaResource|JsonResponse
    {
        $user = $request->user();
        $workspace = $user->currentWorkspace;
        $gate = Gate::inspect('useAi', $workspace->account);
        if ($gate->denied()) {
            return response()->json(['message' => $gate->message()], Response::HTTP_PAYMENT_REQUIRED);
        }

        $connection = null;
        if (ChatGptPlan::available()) {
            $connection = $chatgpt->connection($workspace->id, $user->id);
            if (! $connection?->canGenerate()) {
                return response()->json([
                    'message' => __('create.ideas.errors.chatgpt_connect'),
                ], Response::HTTP_CONFLICT);
            }
            if (! $connection->allows('ideas')) {
                $request->validate(['chatgpt_consent' => ['accepted']]);
            }
        }

        $context = [];
        if ($request->boolean('include_brand_profile')) {
            $brand = $workspace->goodform_brand_profile;
            if (blank($brand)) {
                throw ValidationException::withMessages(['include_brand_profile' => 'The brand profile changed. Reopen Generate ideas to review your selection.']);
            }
            $context['brand_profile'] = $brand;
        }
        if ($request->filled('channel_id')) {
            $channel = $workspace->socialAccounts()->connected()->find($request->validated('channel_id'));
            if ($channel === null) {
                throw ValidationException::withMessages(['channel_id' => 'Choose a connected channel in this workspace.']);
            }
            [$context['posts'], $context['scope']] = BuildBrainContext::collectEvidence($channel);
            $context['channel_context'] = BuildInstagramAudience::brainEvidence($workspace, $channel);
            if ($context['posts'] !== []) {
                $format = PublicationContentType::from($context['posts'][0]['content_type']);
                $context['measured_experiments'] = app(BuildGoodformLearning::class)->memory($workspace->id, $channel->id, $format);
            }
        }

        try {
            $idea = GenerateIdea::execute(
                user: $user,
                business: (string) $request->validated('business'),
                audience: (string) $request->validated('audience'),
                notes: $request->validated('notes'),
                connection: $connection,
                context: $context,
            );
        } catch (ChatGptPlanException $exception) {
            return response()->json(['message' => $exception->getMessage()], match ($exception->getCode()) {
                401 => Response::HTTP_CONFLICT,
                403 => Response::HTTP_FORBIDDEN,
                429 => Response::HTTP_TOO_MANY_REQUESTS,
                default => Response::HTTP_BAD_GATEWAY,
            });
        } catch (AiException|RequestException|ConnectionException) {
            $idea = null;
        }

        if ($idea === null) {
            return response()->json(['message' => __('create.ideas.errors.generate_failed')], Response::HTTP_BAD_GATEWAY);
        }

        return new GeneratedIdeaResource($idea);
    }
}
