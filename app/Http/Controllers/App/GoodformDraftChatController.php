<?php

declare(strict_types=1);

namespace App\Http\Controllers\App;

use App\Actions\Goodform\BrandProfile;
use App\Actions\Goodform\RenderChatSlide;
use App\Actions\Post\CreatePosts;
use App\Actions\Post\UpdatePost;
use App\Ai\Agents\DraftChatAssistant;
use App\Dto\MediaItem;
use App\Enums\Post\Status;
use App\Enums\PostPlatform\ContentType;
use App\Enums\SocialAccount\Platform;
use App\Exceptions\ChatGptPlanException;
use App\Models\GoodformBrainRun;
use App\Models\GoodformChat;
use App\Models\Media;
use App\Models\Post;
use App\Models\User;
use App\Models\Workspace;
use App\Services\ChatGptPlan;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Validator;
use Illuminate\Support\Str;
use Inertia\Inertia;
use Inertia\Response;

final class GoodformDraftChatController extends Controller
{
    private function chats(User $user): Builder
    {
        return GoodformChat::query()->where('workspace_id', $user->current_workspace_id)->where('user_id', $user->id);
    }

    private function draft(Workspace $workspace, ?string $id, bool $requireDraft = true): ?Post
    {
        if (! $id) {
            return null;
        }
        $post = $workspace->posts()->findOrFail($id);
        $this->authorize('update', $post);
        abort_unless(! $requireDraft || $post->status === Status::Draft, 409, 'This post is no longer a draft.');

        return $post;
    }

    public function index(Request $request): Response
    {
        $data = $request->validate(['post' => 'nullable|uuid', 'chat' => 'nullable|uuid']);
        $user = $request->user();
        $this->authorize('createPost', $user->currentWorkspace);
        $recent = $this->chats($user)->latest('updated_at');
        $chat = isset($data['chat']) ? (clone $recent)->findOrFail($data['chat']) : (isset($data['post']) ? (clone $recent)->where('post_id', $data['post'])->first() : null);
        $draft = $this->draft($user->currentWorkspace, $chat?->post_id ?? $data['post'] ?? null, requireDraft: ! $chat);

        return Inertia::render('goodform/Chat', [
            'recent' => $recent->limit(35)->get(['id', 'title']),
            'thread' => $chat ? [...$chat->only(['id', 'title']), 'turns' => $this->displayTurns($chat->turns)] : null,
            'draft' => $draft?->id,
            'previews' => $this->previews($draft),
            'readOnly' => $draft !== null && $draft->status !== Status::Draft,
            'chatChannels' => Inertia::always($user->currentWorkspace->socialAccounts()->connected()->whereIn('platform', [Platform::Instagram, Platform::InstagramFacebook])->get()->map(fn ($c) => ['id' => $c->id, 'name' => $c->handle_label])->values()),
        ]);
    }

    public function models(Request $request, ChatGptPlan $plan): JsonResponse
    {
        $user = $request->user();
        $this->authorize('createPost', $user->currentWorkspace);
        $connection = $plan->connection($user->current_workspace_id, $user->id);
        abort_unless(ChatGptPlan::available() && $connection?->canGenerate(), 409, 'Connect ChatGPT in Brain Studio to start chatting.');
        abort_unless($connection->allows('agent') && $connection->allows('writing'), 403, 'Enable agent tasks and writing in your ChatGPT settings.');
        try {
            return response()->json(['models' => $plan->availableModels($connection), 'default' => $connection->registration['model']]);
        } catch (ChatGptPlanException $error) {
            abort(409, $error->getMessage());
        }
    }

    public function send(Request $request, ChatGptPlan $plan): JsonResponse
    {
        $data = $request->validate([
            'chat_id' => 'required|uuid', 'request_id' => 'required|uuid', 'turn_count' => 'required|integer|min:0|max:100',
            'post_id' => 'nullable|uuid', 'channel_id' => 'nullable|uuid', 'message' => 'required|string|max:6000', 'model' => 'required|string|max:160',
        ]);
        $user = $request->user();
        $workspace = $user->currentWorkspace;
        $this->authorize('createPost', $workspace);
        $this->authorize('useAi', $workspace->account);
        $connection = $plan->connection($workspace->id, $user->id);
        abort_unless(ChatGptPlan::available() && $connection?->canGenerate(), 409, 'Reconnect ChatGPT in Brain Studio.');
        abort_unless($connection->allows('agent') && $connection->allows('writing'), 403, 'Enable agent tasks and writing in ChatGPT settings.');
        set_time_limit(150);
        $lock = Cache::lock('goodform-chat-turn:'.$data['chat_id'], 160);
        abort_unless($lock->get(), 409, 'This chat is already responding. Try again after it finishes.');
        try {
            $chat = $this->chats($user)->find($data['chat_id']);
            $turns = $chat?->turns ?? [];
            if ($chat && collect($turns)->contains('request_id', $data['request_id'])) {
                return response()->json(['turns' => $this->displayTurns($turns), 'post_id' => $chat->post_id, 'previews' => $this->previews($this->draft($workspace, $chat->post_id))]);
            }
            abort_unless(count($turns) === $data['turn_count'] && count($turns) < 100, 409, 'Reopen this chat or start a new conversation.');
            if ($chat) {
                abort_unless($chat->post_id === ($data['post_id'] ?? null), 409, 'Reopen the chat for its current draft.');
            }
            $post = $this->draft($workspace, $data['post_id'] ?? null);
            $revision = $post?->review_revision;
            $fingerprint = $post ? $this->fingerprint($post) : null;
            $channel = $post?->socialAccount ?? (isset($data['channel_id']) ? $workspace->socialAccounts()->connected()->findOrFail($data['channel_id']) : null);
            $context = ['channel' => $channel?->handle_label, 'caption' => $post?->content, 'slides' => $this->slideTexts($user, $post)];
            if ($connection->allows('ideas')) {
                $context['brand'] = Str::limit(BrandProfile::read($workspace)['markdown'] ?? '', 6000);
                $context['recent_posts'] = $workspace->posts()
                    ->where('status', Status::Published)
                    ->when($channel, fn ($query) => $query->where('social_account_id', $channel->id))
                    ->latest('published_at')->limit(8)->get(['content', 'published_at'])
                    ->map(fn ($publication) => [
                        'date' => $publication->published_at,
                        'excerpt' => Str::limit(strip_tags($publication->content ?? ''), 350),
                    ]);
            }
            abort_unless(in_array($data['model'], $plan->availableModels($connection), true), 422, 'Select a model from your ChatGPT connection.');
            $history = collect(array_slice($turns, -12))->map(fn ($turn) => array_intersect_key($turn, array_flip(['user', 'assistant', 'change'])));
            $result = $plan->generate(
                $connection,
                $connection->registration['client_id'],
                $data['model'],
                new DraftChatAssistant,
                'goodform_draft_chat',
                json_encode(['workspace' => $context, 'history' => $history, 'user' => $data['message']], JSON_THROW_ON_ERROR),
                allowModelSelection: true,
            );
            Validator::make($result, [
                'action' => 'required|in:reply,create_carousel,edit_slide,edit_caption',
                'message' => 'required|string|max:10000',
                'slides' => 'present|array|max:10',
                'slides.*' => 'required|string|max:500',
                'caption' => 'present|nullable|string|max:2200',
                'slide_number' => 'required|integer',
            ])->validate();

            return DB::transaction(function () use ($data, $result, $chat, $turns, $workspace, $user, $post, $revision, $fingerprint, $channel, $connection) {
                $connection->refresh();
                abort_unless($connection->canGenerate() && $connection->allows('agent') && $connection->allows('writing'), 403, 'Chat permissions changed.');
                if ($post) {
                    $post = $workspace->posts()->lockForUpdate()->findOrFail($post->id);
                    abort_unless($post->status === Status::Draft && $post->review_revision === $revision && $this->fingerprint($post) === $fingerprint, 409, 'The draft changed. Send the request again using the latest version.');
                }
                $action = $result['action'];
                $change = null;
                $undo = null;
                if ($action === 'create_carousel') {
                    abort_unless($channel?->platform->network() === 'instagram' && (! $post || $post->content_type === ContentType::InstagramFeed), 422, 'Choose an Instagram feed channel for this carousel.');
                    abort_if($post && filled($post->media), 422, 'Start a new chat for a new carousel, or ask to edit one existing slide.');
                    $total = count($result['slides']);
                    abort_unless($total >= 2, 422, 'The response needs at least two slides. Try again.');
                    $media = [];
                    foreach ($result['slides'] as $i => $slide) {
                        $media[] = RenderChatSlide::make($workspace, $slide, $i + 1, $total);
                    }
                    $fields = ['status' => Status::Draft->value, 'media' => $media, 'content' => $result['caption']];
                    if ($post) {
                        UpdatePost::execute($workspace, $post, $fields, $user);
                    } else {
                        $post = CreatePosts::execute($workspace, $user, [...$fields, 'destinations' => [['social_account_id' => $channel->id, 'content_type' => ContentType::InstagramFeed->value]]])->sole();
                    }
                    $change = "Saved {$total} slides to draft";
                } elseif ($action === 'edit_slide') {
                    $number = $result['slide_number'];
                    $media = $post?->media ?? [];
                    abort_unless($post?->content_type === ContentType::InstagramFeed && $number >= 1 && isset($media[$number - 1]) && count($result['slides']) === 1 && ($media[$number - 1]['type'] ?? '') === 'image', 422, 'Choose an existing image slide to edit.');
                    $item = $media[$number - 1];
                    $original = Media::query()->where('post_id', $post->id)->find($item['id']);
                    if ($original) {
                        $backup = $workspace->addMediaFromStoredPath($original->path, $original->original_filename, $original->mime_type, $original->size, Media::COLLECTION_UPLOADS, $item['meta'] ?? []);
                        $undo = ['backup' => $backup->id, 'index' => $number - 1];
                    }
                    $height = (int) round(1080 * data_get($item, 'meta.height', 1350) / max(1, (int) data_get($item, 'meta.width', 1080)));
                    $media[$number - 1] = RenderChatSlide::make($workspace, $result['slides'][0], $number, count($media), max(566, min(1440, $height)));
                    UpdatePost::execute($workspace, $post, ['status' => Status::Draft->value, 'media' => $media], $user);
                    $change = "Saved slide {$number}";
                } elseif ($action === 'edit_caption') {
                    abort_unless($post && filled($result['caption']), 422, 'Open a saved draft to change its caption.');
                    $undo = ['caption' => $post->content ?? ''];
                    UpdatePost::execute($workspace, $post, ['status' => Status::Draft->value, 'content' => $result['caption']], $user);
                    $change = 'Saved caption';
                }
                $turns[] = ['request_id' => $data['request_id'], 'user' => $data['message'], 'assistant' => $result['message'], 'change' => $change, 'undo' => $undo ? [...$undo, 'after' => $this->fingerprint($post->refresh())] : null, 'slides' => $action === 'reply' ? [] : $result['slides'], 'model' => $data['model']];
                $record = $chat ?? new GoodformChat(['id' => $data['chat_id'], 'user_id' => $user->id, 'workspace_id' => $workspace->id, 'title' => Str::limit($data['message'], 85)]);
                $record->fill(['turns' => $turns, 'post_id' => $post?->id])->save();

                return response()->json(['turns' => $this->displayTurns($turns), 'post_id' => $post?->id, 'previews' => $this->previews($post?->refresh())]);
            });
        } catch (ChatGptPlanException $error) {
            abort(in_array($error->getCode(), [401, 403, 429], true) ? $error->getCode() : 502, $error->getMessage());
        } finally {
            $lock->release();
        }
    }

    public function undo(Request $request, string $chat): JsonResponse
    {
        $data = $request->validate(['request_id' => 'required|uuid']);
        $user = $request->user();
        $workspace = $user->currentWorkspace;
        $lock = Cache::lock('goodform-chat-turn:'.$chat, 30);
        abort_unless($lock->get(), 409, 'Wait for the current turn to finish.');
        try {
            return DB::transaction(function () use ($chat, $user, $workspace, $data) {
                $record = $this->chats($user)->lockForUpdate()->findOrFail($chat);
                $turns = $record->turns;
                $i = array_key_last($turns);
                $undo = $turns[$i]['undo'] ?? null;
                abort_unless($undo && $turns[$i]['request_id'] === $data['request_id'], 409, 'Only the latest edit can be undone.');
                $post = $workspace->posts()->lockForUpdate()->findOrFail($record->post_id);
                $this->authorize('update', $post);
                abort_unless($post->status === Status::Draft && $this->fingerprint($post) === $undo['after'], 409, 'The draft has changed since this edit.');
                if (isset($undo['backup'])) {
                    $backup = Media::query()->temporaryUploads()->where('workspace_id', $workspace->id)->find($undo['backup']);
                    abort_unless($backup, 410, 'The original slide is no longer available.');
                    $items = $post->media;
                    $items[$undo['index']] = MediaItem::fromMedia($backup)->toArray();
                    $fields = ['media' => $items];
                } else {
                    $fields = ['content' => $undo['caption']];
                }
                UpdatePost::execute($workspace, $post, ['status' => Status::Draft->value, ...$fields], $user);
                $turns[$i]['undo'] = null;
                $turns[$i]['change'] = 'Edit undone';
                $turns[$i]['slides'] = [];
                $record->update(['turns' => $turns]);

                return response()->json(['turns' => $this->displayTurns($turns), 'previews' => $this->previews($post->refresh())]);
            });
        } finally {
            $lock->release();
        }
    }

    private function displayTurns(array $turns): array
    {
        return array_map(static function (array $turn): array {
            $html = Str::markdown($turn['assistant'], [
                'html_input' => 'strip',
                'allow_unsafe_links' => false,
                'max_nesting_level' => 24,
            ]);
            $turn['assistant_html'] = strip_tags($html, '<p><strong><em><ul><ol><li><blockquote><code><pre><h1><h2><h3><h4><h5><h6><a><br><hr>');

            return $turn;
        }, $turns);
    }

    private function previews(?Post $post): array
    {
        if (! $post || ! $post->media) {
            return [];
        }
        $rows = Media::query()->where('post_id', $post->id)->whereIn('id', array_column($post->media, 'id'))->get()->keyBy('id');

        return collect($post->media)->values()->map(function ($item, $index) use ($rows) {
            $row = $rows->get($item['id'] ?? '');
            if (! $row?->isImage()) {
                return null;
            }

            return ['number' => $index + 1, 'url' => $row->url, 'text' => data_get($item, 'meta.slide_text') ?? data_get($item, 'meta.alt_text')];
        })->filter()->values()->all();
    }

    private function fingerprint(Post $post): string
    {
        return hash('sha256', serialize([$post->content, $post->media, $post->content_type, $post->meta]));
    }

    private function slideTexts(User $user, ?Post $post): array
    {
        if (! $post || ! $post->media) {
            return [];
        }
        $run = GoodformBrainRun::query()->forAuthor($user->currentWorkspace, $user)->where(fn ($q) => $q->where('draft_ids->A', $post->id)->orWhere('draft_ids->B', $post->id)->orWhere('draft_ids->C', $post->id))->first();
        $candidate = $run ? collect($run->result['candidates'])->firstWhere('id', array_search($post->id, $run->draft_ids, true)) : null;
        $outline = $candidate ? [$candidate['title'], ...$candidate['outline'], 'What would you add?'] : [];

        return collect($post->media)->map(fn ($item, $i) => data_get($item, 'meta.slide_text') ?? data_get($item, 'meta.alt_text') ?? (($item['name'] ?? $item['original_filename'] ?? '') === 'slide-'.($i + 1).'.jpg' ? ($outline[$i] ?? null) : null))->all();
    }
}
