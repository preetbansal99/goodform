<?php

declare(strict_types=1);

namespace App\Http\Controllers\App;

use App\Actions\Ai\AssistPostContent;
use App\Enums\Ai\PostAssistantMode;
use App\Enums\PostHog\AiEvent;
use App\Enums\PostPlatform\ContentType;
use App\Enums\SocialAccount\Platform;
use App\Exceptions\ChatGptPlanException;
use App\Http\Requests\App\Ai\AssistPostContentRequest;
use App\Jobs\PostHog\CaptureAccountEvent;
use App\Services\ChatGptPlan;
use App\Services\PostHogService;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\RequestException;
use Illuminate\Http\JsonResponse;
use Illuminate\Support\Facades\Gate;
use Laravel\Ai\Exceptions\AiException;
use Symfony\Component\HttpFoundation\Response;

class PostAiAssistantController extends Controller
{
    public function __invoke(AssistPostContentRequest $request, ChatGptPlan $chatgpt): JsonResponse
    {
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
            } elseif (blank(config('ai.providers.'.config('ai.default').'.key'))) {
                return response()->json(
                    ['message' => __('create.ideas.errors.chatgpt_connect')],
                    Response::HTTP_CONFLICT,
                );
            }
        }

        $mode = PostAssistantMode::from($request->string('mode')->toString());

        try {
            $content = AssistPostContent::execute(
                workspace: $workspace,
                user: $request->user(),
                mode: $mode,
                currentContent: $request->string('current_content')->toString(),
                prompt: $request->input('prompt'),
                previousContent: $request->input('previous_content'),
                platform: $request->enum('platform', Platform::class),
                contentType: $request->enum('content_type', ContentType::class),
                account: $request->filled('social_account_id')
                    ? $workspace->socialAccounts()->find($request->input('social_account_id'))
                    : null,
                connection: $connection,
            );
        } catch (ChatGptPlanException $exception) {
            return response()->json(['message' => $exception->getMessage()], match ($exception->getCode()) {
                401 => Response::HTTP_CONFLICT,
                403 => Response::HTTP_FORBIDDEN,
                429 => Response::HTTP_TOO_MANY_REQUESTS,
                default => Response::HTTP_BAD_GATEWAY,
            });
        } catch (AiException|RequestException|ConnectionException) {
            return response()->json(['message' => __('posts.composer.assistant_error')], Response::HTTP_BAD_GATEWAY);
        }

        rescue(function () use ($request, $workspace, $mode): void {
            CaptureAccountEvent::dispatchIf(
                PostHogService::isEnabled(),
                (string) $request->user()->id,
                (string) $workspace->account_id,
                AiEvent::AssistUsed,
                [
                    'mode' => $mode->value,
                    'workspace_id' => (string) $workspace->id,
                ],
            );
        });

        return response()->json(['content' => $content]);
    }
}
