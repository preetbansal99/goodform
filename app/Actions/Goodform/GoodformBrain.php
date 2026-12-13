<?php

declare(strict_types=1);

namespace App\Actions\Goodform;

use App\Actions\Post\CreatePosts;
use App\Ai\Agents\GoodformStrategist;
use App\Enums\BrainFormat;
use App\Enums\BrainRunStatus;
use App\Enums\Post\CreatedVia;
use App\Enums\Post\Status;
use App\Exceptions\ChatGptPlanException;
use App\Jobs\Agent\GenerateBrainDirections;
use App\Models\GoodformBrainRun;
use App\Models\GoodformChatGptConnection;
use App\Models\Post;
use App\Models\SocialAccount;
use App\Models\User;
use App\Models\Workspace;
use App\Services\ChatGptPlan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Validator;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use Laravel\Ai\AiManager;
use Laravel\Ai\Files\Image;
use Laravel\Ai\Responses\StructuredAgentResponse;
use RuntimeException;
use Throwable;

class GoodformBrain
{
    public const array FEEDBACK_DIMENSIONS = [
        'grounding', 'creator_fit', 'originality', 'execution_detail', 'measurement', 'voice',
    ];

    /** @return array{provider: string, model: string, hash: string, configured: bool, local: bool, chatgpt?: GoodformChatGptConnection|null} */
    public static function provider(string $workspaceId, string $userId): array
    {
        $chatGptProvider = static function () use ($workspaceId, $userId): array {
            $connection = app(ChatGptPlan::class)->connection($workspaceId, $userId);
            $model = $connection?->registration['model'] ?? '';

            return [
                'provider' => ChatGptPlan::PROVIDER,
                'model' => $model,
                'hash' => hash('sha256', json_encode([ChatGptPlan::PROVIDER, $model, $connection?->registration['client_id'] ?? null], JSON_THROW_ON_ERROR)),
                'configured' => $connection?->canGenerate() ?? false,
                'local' => false,
                'chatgpt' => $connection,
            ];
        };

        $provider = (string) config('goodform_brain.provider');
        if ($provider === ChatGptPlan::PROVIDER && ChatGptPlan::available()) {
            return $chatGptProvider();
        }

        $settings = $provider === ChatGptPlan::PROVIDER ? [] : (array) config("ai.providers.{$provider}");
        $driver = data_get($settings, 'driver');
        $isSupportedDriver = in_array($driver, ['openai', 'anthropic', 'gemini', 'openai-compatible', 'openrouter', 'deepseek', 'groq', 'mistral', 'xai'], true);

        $url = trim((string) data_get($settings, 'url', ''));
        $isLoopback = false;
        if ($url === '') {
            $validEndpoint = $driver !== 'openai-compatible';
        } else {
            $parts = filter_var($url, FILTER_VALIDATE_URL) !== false ? parse_url($url) : false;
            if (! is_array($parts) || isset($parts['user']) || isset($parts['pass'])) {
                $validEndpoint = false;
            } else {
                $scheme = strtolower((string) ($parts['scheme'] ?? ''));
                $host = strtolower((string) ($parts['host'] ?? ''));
                $isLoopback = $driver === 'openai-compatible'
                    && in_array($scheme, ['http', 'https'], true)
                    && in_array($host, ['127.0.0.1', 'localhost'], true);
                $validEndpoint = $scheme === 'https' || $isLoopback;
            }
        }

        $model = (string) config('goodform_brain.model');
        if (blank($model)) {
            $model = (string) data_get($settings, 'models.text.default', '');
        }
        if (blank($model) && $isSupportedDriver) {
            $model = (string) rescue(
                fn (): string => (string) app(AiManager::class)->textProvider($provider)->defaultTextModel(),
                '',
                report: false,
            );
        }

        $hasCredentials = filled(data_get($settings, 'key')) || $isLoopback;
        $configured = $isSupportedDriver && $validEndpoint && $hasCredentials && filled($model);

        $hosted = [
            'provider' => $provider,
            'model' => $model,
            'hash' => hash('sha256', json_encode([$provider, $model, $driver, $url], JSON_THROW_ON_ERROR)),
            'configured' => $configured,
            'local' => $isLoopback,
        ];

        if ($hosted['configured']) {
            return $hosted;
        }

        if (ChatGptPlan::available()) {
            return $chatGptProvider();
        }

        return $hosted;
    }

    /**
     * @param  array<string, mixed>  $input
     * @param  list<array<string, mixed>>  $publicTrends
     */
    public static function prepare(Workspace $workspace, User $author, array $input, array $publicTrends): GoodformBrainRun
    {
        $channel = null;
        if (filled($input['channel_id'] ?? null)) {
            $channel = self::connectedChannel($workspace, $input['channel_id']);
        }

        $source = filled($input['source_id'] ?? null) ? BuildBrainContext::source($channel, $input['source_id']) : null;
        $format = BrainFormat::from($input['format']);
        $context = BuildBrainContext::execute(
            $workspace,
            $author,
            $format,
            ['niche' => $input['niche'], 'voice' => $input['voice'], 'goal' => $input['goal']],
            $input['brief'],
            $channel,
            $publicTrends,
            $source,
        );
        if ($input['include_visual'] ?? false) {
            $preview = BuildBrainContext::imagePreview($source);
            if ($preview === null) {
                throw ValidationException::withMessages(['include_visual' => 'Choose a post with an available Instagram image preview.']);
            }
            $context['visual_reference'] = ['evidence_id' => 'post:'.$source->id, 'preview_url' => $preview];
        }
        if (($input['include_brand_profile'] ?? true) && $workspace->goodform_brand_profile !== null) {
            $context['brand_profile'] = $workspace->goodform_brand_profile;
        }

        $brief = json_encode($context, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
        $config = self::provider($workspace->id, $author->id);

        return GoodformBrainRun::query()->create([
            'workspace_id' => $workspace->id,
            'user_id' => $author->id,
            'format' => $format,
            'provider' => $config['provider'],
            'model' => $config['model'],
            'configuration_hash' => $config['hash'],
            'brief_hash' => hash('sha256', $brief),
            'brief' => $brief,
            'status' => BrainRunStatus::Prepared,
        ]);
    }

    public static function generate(Workspace $workspace, GoodformBrainRun $run, string $acceptedHash, bool $background = false): void
    {
        if (! hash_equals($run->brief_hash, $acceptedHash)) {
            throw ValidationException::withMessages(['run' => 'Reload this brief and review the current context before generating.']);
        }

        if ($run->status === BrainRunStatus::Complete) {
            return;
        }

        if ($run->status !== BrainRunStatus::Prepared || $run->isExpired()) {
            throw ValidationException::withMessages(['run' => 'This brief is expired or already attempted. Prepare a new brief to generate again.']);
        }

        if ($run->hasOutdatedBrandProfile($workspace)) {
            throw ValidationException::withMessages(['run' => 'The brand profile changed. Prepare a new brief before generating.']);
        }

        $configuration = self::provider($run->workspace_id, $run->user_id);
        if (! $configuration['configured'] || ! hash_equals($run->configuration_hash, $configuration['hash'])) {
            throw ValidationException::withMessages(['run' => 'Hosted AI is unavailable for this brief. Check the configuration and prepare a new brief.']);
        }

        $claimed = GoodformBrainRun::query()->whereKey($run->id)
            ->where('status', BrainRunStatus::Prepared->value)
            ->update(['status' => BrainRunStatus::Running->value, 'consented_at' => now()]);
        if ($claimed !== 1) {
            throw ValidationException::withMessages(['run' => 'This brief was already started. Reload it to see its status.']);
        }

        if ($background) {
            GenerateBrainDirections::dispatch($run->id);

            return;
        }
        self::finishGeneration($run, $configuration);
    }

    public static function finishGeneration(GoodformBrainRun $run, array $configuration): void
    {
        try {
            $run->update([
                'result' => self::validateResult(self::requestDirections($run, $configuration), $run),
                'status' => BrainRunStatus::Complete,
            ]);
        } catch (Throwable $exception) {
            $run->update(['status' => BrainRunStatus::Failed]);
            Log::warning('Goodform Brain Studio generation failed.', ['run' => $run->id, 'exception' => $exception::class, 'fields' => $exception instanceof ValidationException ? array_keys($exception->errors()) : []]);

            $message = $exception instanceof ChatGptPlanException ? $exception->getMessage() : ($run->provider === ChatGptPlan::PROVIDER
                ? 'ChatGPT could not generate directions. Check your plan usage or reconnect, then prepare a new brief.'
                : 'The hosted model did not return a valid result. No draft was created. Prepare a new brief to try again.');

            throw ValidationException::withMessages(['run' => $message]);
        }
    }

    /** @return array<string, mixed> */
    private static function requestDirections(GoodformBrainRun $run, array $configuration): array
    {
        $context = $run->context();
        $imageUrl = data_get($context, 'visual_reference.preview_url');
        $prompt = $run->brief;
        if ($imageUrl !== null) {
            unset($context['visual_reference']['preview_url']);
            $prompt = json_encode($context, JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
        }
        if ($run->provider === ChatGptPlan::PROVIDER) {
            $connection = $configuration['chatgpt'];

            return app(ChatGptPlan::class)->generate(
                $connection,
                $connection->registration['client_id'],
                $run->model,
                new GoodformStrategist(array_column($run->context()['evidence'], 'id')),
                'goodform_brain_directions',
                $prompt,
                $imageUrl,
            );
        }

        $response = (new GoodformStrategist)->prompt($prompt, attachments: $imageUrl === null ? [] : [Image::fromUrl($imageUrl)], provider: $run->provider, model: $run->model, timeout: 90);
        if (! $response instanceof StructuredAgentResponse) {
            throw new RuntimeException('Brain Studio expected structured output.');
        }

        return $response->toArray();
    }

    public static function createDraft(Workspace $workspace, User $actor, GoodformBrainRun $run, string $candidateId, string $channelId): Post
    {
        return DB::transaction(function () use ($workspace, $actor, $run, $candidateId, $channelId): Post {
            $run = GoodformBrainRun::query()->forAuthor($workspace, $actor)->lockForUpdate()->findOrFail($run->id);
            $candidate = self::candidate($run, $candidateId);
            $drafts = $run->draft_ids ?? [];
            if (isset($drafts[$candidateId])) {
                $draft = $workspace->posts()->find($drafts[$candidateId]);
                if ($draft === null) {
                    throw ValidationException::withMessages(['draft' => 'This direction’s draft was deleted. Prepare a new brief to make another draft.']);
                }

                return $draft;
            }

            $channel = self::connectedChannel($workspace, $channelId, lock: true);
            $post = CreatePosts::execute($workspace, $actor, [
                'status' => Status::Draft->value,
                'created_via' => CreatedVia::Web,
                'content' => $candidate['publishable_text'],
                'destinations' => [[
                    'social_account_id' => $channel->id,
                    'content_type' => $run->format->draftType($channel->platform)->value,
                ]],
            ])->sole();
            $run->update(['draft_ids' => [...$drafts, $candidateId => $post->id]]);

            return $post;
        });
    }

    /** @param array<string, mixed> $review */
    public static function saveFeedback(Workspace $workspace, User $actor, GoodformBrainRun $run, array $review): void
    {
        DB::transaction(function () use ($workspace, $actor, $run, $review): void {
            $run = GoodformBrainRun::query()->forAuthor($workspace, $actor)->lockForUpdate()->findOrFail($run->id);
            $candidate = self::candidate($run, $review['candidate_id']);
            $reviews = $run->feedback ?? [];
            $latest = collect($reviews)->last(fn (array $saved): bool => $saved['candidate_id'] === $candidate['id']);
            if (data_get($latest, 'id') !== ($review['previous_id'] ?? null)) {
                throw ValidationException::withMessages(['feedback' => 'Feedback changed. Reload the brief before saving.']);
            }

            $run->update(['feedback' => [...$reviews, [
                ...$review,
                'id' => (string) Str::uuid7(),
                'candidate_title' => $candidate['title'],
                'created_at' => now()->toIso8601String(),
            ]]]);
        });
    }

    private static function connectedChannel(Workspace $workspace, string $id, bool $lock = false): SocialAccount
    {
        $channels = $workspace->socialAccounts()->connected();
        if ($lock) {
            $channels->lockForUpdate();
        }
        $channel = $channels->find($id);
        if ($channel === null) {
            throw ValidationException::withMessages(['channel_id' => 'Choose a connected channel in this workspace.']);
        }

        return $channel;
    }

    /** @return array<string, mixed> */
    private static function candidate(GoodformBrainRun $run, string $id): array
    {
        if ($run->status !== BrainRunStatus::Complete) {
            throw ValidationException::withMessages(['run' => 'Generate directions before selecting one.']);
        }

        $candidate = collect($run->result['candidates'])->firstWhere('id', $id);
        if ($candidate === null) {
            throw ValidationException::withMessages(['candidate_id' => 'Choose a direction from this brief.']);
        }

        return $candidate;
    }

    /**
     * @param  array<string, mixed>  $result
     * @return array<string, mixed>
     */
    private static function validateResult(array $result, GoodformBrainRun $run): array
    {
        $context = $run->context();
        $ids = collect($context['evidence'])->pluck('id')->all();
        $selected = $context['selected_post_id'] ?? null;
        $textLimit = $run->format === BrainFormat::Tweet ? 280 : 1200;
        $candidate = 'result.candidates.*';
        $experiment = "{$candidate}.experiment";
        $valid = Validator::make(['result' => $result], [
            'result' => ['required', 'array:candidates,selected_id,selection_reason,missing_data'],
            'result.candidates' => ['required', 'array', 'list', 'size:3'],
            $candidate => ['required', 'array:id,title,hook,audience_value,outline,publishable_text,evidence_ids,hypothesis,why_this_creator,production_plan,experiment,limitations'],
            "{$candidate}.id" => ['required', Rule::in(['A', 'B', 'C']), 'distinct:strict'],
            "{$candidate}.title" => ['required', 'string', 'max:200', 'distinct:ignore_case'],
            "{$candidate}.hook" => ['required', 'string', 'max:500', 'distinct:ignore_case'],
            "{$candidate}.audience_value" => ['required', 'string', 'max:600'],
            "{$candidate}.outline" => ['required', 'array', 'list', 'max:8'],
            "{$candidate}.outline.*" => ['required', 'string', 'max:600'],
            "{$candidate}.publishable_text" => ['required', 'string', "max:{$textLimit}"],
            "{$candidate}.evidence_ids" => [
                'present', 'array', 'list', 'max:8',
                Rule::when($ids !== [], ['min:1']),
                Rule::when($selected !== null, ['contains:'.$selected]),
            ],
            "{$candidate}.evidence_ids.*" => ['required', 'string', Rule::in($ids)],
            "{$candidate}.hypothesis" => ['required', 'string', 'max:600'],
            "{$candidate}.why_this_creator" => ['required', 'string', 'max:600'],
            "{$candidate}.production_plan" => ['required', 'string', 'max:1000'],
            $experiment => ['required', 'array:change,primary_metric,window_hours,comparison,confounders'],
            "{$experiment}.change" => ['required', 'string', 'max:400'],
            "{$experiment}.primary_metric" => ['required', 'string', 'max:80'],
            "{$experiment}.window_hours" => ['required', 'integer:strict', Rule::in([24, 48, 168])],
            "{$experiment}.comparison" => ['required', 'string', 'max:600'],
            "{$experiment}.confounders" => ['required', 'array', 'list', 'max:6'],
            "{$experiment}.confounders.*" => ['required', 'string', 'max:300'],
            "{$candidate}.limitations" => ['required', 'array', 'list', 'max:6'],
            "{$candidate}.limitations.*" => ['required', 'string', 'max:300'],
            'result.selected_id' => ['required', Rule::in(['A', 'B', 'C'])],
            'result.selection_reason' => ['required', 'string', 'max:500'],
            'result.missing_data' => ['present', 'array', 'list', 'max:8'],
            'result.missing_data.*' => ['required', 'string', 'max:300'],
        ])->validate();

        return $valid['result'];
    }
}
