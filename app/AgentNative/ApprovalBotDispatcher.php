<?php

declare(strict_types=1);

namespace App\AgentNative;

use App\Enums\Post\Status as PostStatus;
use App\Models\ApprovalBotDelivery;
use App\Models\Post;
use App\Support\PostApproval;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

final class ApprovalBotDispatcher
{
    public function __construct(
        private readonly PrivacyRedactor $privacy,
    ) {}

    /**
     * Create an out-of-band approval card for Slack, Telegram, or WhatsApp bound to PostApproval::digest().
     *
     * @return array{delivery_id: string, channel: string, opaque_approval_id: string, bound_revision: int, bound_content_hash: string, signature: string, payload: array<string, mixed>}
     */
    public function buildCard(Post $post, string $channel = 'slack', int $ttlHours = 24): array
    {
        $channel = strtolower($channel);
        if (! in_array($channel, ['slack', 'telegram', 'whatsapp'], true)) {
            throw ValidationException::withMessages(['channel' => 'Channel must be slack, telegram, or whatsapp.']);
        }

        $digest = PostApproval::digest($post);
        $opaqueId = $this->privacy->issueOpaqueApprovalId(
            $post->workspace_id,
            'out-of-band-approve',
            [
                'post_id' => $post->id,
                'revision' => (int) $post->review_revision,
                'digest' => $digest,
            ],
        );

        $delivery = ApprovalBotDelivery::create([
            'workspace_id' => $post->workspace_id,
            'post_id' => $post->id,
            'channel' => $channel,
            'opaque_approval_id' => $opaqueId,
            'bound_revision' => (int) $post->review_revision,
            'bound_content_hash' => $digest,
            'status' => 'sent',
            'expires_at' => now()->addHours(max(1, min(168, $ttlHours))),
        ]);

        $preview = mb_substr((string) $post->content, 0, 280);
        $signature = $this->signCallback($opaqueId, 'approved');

        $payload = match ($channel) {
            'slack' => [
                'blocks' => [
                    ['type' => 'section', 'text' => ['type' => 'mrkdwn', 'text' => "*Goodform Approval Needed* (Rev {$post->review_revision})\n{$preview}"]],
                    [
                        'type' => 'actions',
                        'elements' => [
                            ['type' => 'button', 'style' => 'primary', 'text' => ['type' => 'plain_text', 'text' => 'Approve'], 'value' => $opaqueId],
                            ['type' => 'button', 'style' => 'danger', 'text' => ['type' => 'plain_text', 'text' => 'Reject'], 'value' => $opaqueId],
                        ],
                    ],
                ],
            ],
            'telegram' => [
                'text' => "Goodform Approval (Rev {$post->review_revision}):\n{$preview}",
                'reply_markup' => [
                    'inline_keyboard' => [[
                        ['text' => 'Approve', 'callback_data' => "approve:{$opaqueId}"],
                        ['text' => 'Reject', 'callback_data' => "reject:{$opaqueId}"],
                    ]],
                ],
            ],
            'whatsapp' => [
                'type' => 'interactive',
                'interactive' => [
                    'type' => 'button',
                    'body' => ['text' => "Goodform Approval (Rev {$post->review_revision}):\n{$preview}"],
                    'action' => [
                        'buttons' => [
                            ['type' => 'reply', 'reply' => ['id' => "approve:{$opaqueId}", 'title' => 'Approve']],
                            ['type' => 'reply', 'reply' => ['id' => "reject:{$opaqueId}", 'title' => 'Reject']],
                        ],
                    ],
                ],
            ],
        };

        return [
            'delivery_id' => $delivery->id,
            'channel' => $channel,
            'opaque_approval_id' => $opaqueId,
            'bound_revision' => (int) $post->review_revision,
            'bound_content_hash' => $digest,
            'signature' => $signature,
            'payload' => $payload,
        ];
    }

    public function signCallback(string $opaqueApprovalId, string $decision): string
    {
        return hash_hmac('sha256', "{$opaqueApprovalId}|{$decision}", (string) config('app.key'));
    }

    /**
     * Handle a signed Slack/Telegram/WhatsApp callback with strict HMAC + opaque ID + PostApproval::digest() checks.
     *
     * @return array<string, mixed>
     */
    public function handleCallback(
        string $opaqueApprovalId,
        string $decision,
        string $signature,
        ?string $actorHandle = null,
    ): array {
        if (! in_array($decision, ['approved', 'rejected'], true)) {
            throw ValidationException::withMessages(['decision' => 'Decision must be approved or rejected.']);
        }

        $expectedSig = $this->signCallback($opaqueApprovalId, $decision);
        if (! hash_equals($expectedSig, $signature)) {
            throw ValidationException::withMessages(['signature' => 'Invalid callback signature.']);
        }

        $delivery = ApprovalBotDelivery::query()
            ->where('opaque_approval_id', $opaqueApprovalId)
            ->first();

        if ($delivery === null) {
            throw ValidationException::withMessages(['opaque_approval_id' => 'Unknown approval delivery.']);
        }

        if ($delivery->status !== 'sent' || $delivery->expires_at->isPast()) {
            throw ValidationException::withMessages(['opaque_approval_id' => 'Approval card is expired or already decided.']);
        }

        /** @var Post $post */
        $post = $delivery->post()->firstOrFail();

        return PostApproval::locked($post, function () use ($delivery, $post, $decision, $actorHandle): array {
            return DB::transaction(function () use ($delivery, $post, $decision, $actorHandle): array {
                $delivery->refresh();
                $post->refresh();

                $currentDigest = PostApproval::digest($post);
                if (
                    ! hash_equals($delivery->bound_content_hash, $currentDigest)
                    || (int) $post->review_revision !== (int) $delivery->bound_revision
                ) {
                    $delivery->forceFill(['status' => 'stale'])->save();

                    throw ValidationException::withMessages([
                        'review_revision' => 'Post was edited after the bot approval card was sent.',
                    ]);
                }

                $delivery->forceFill([
                    'status' => $decision,
                    'actor_handle' => $actorHandle,
                    'decided_at' => now(),
                ])->save();

                if ($decision === 'approved') {
                    $post->forceFill([
                        'approved_revision' => (int) $post->review_revision,
                        'approved_content_hash' => $currentDigest,
                        'approved_at' => now(),
                    ])->save();
                } else {
                    $post->forceFill([
                        'status' => PostStatus::Draft,
                        'approved_revision' => null,
                        'approved_content_hash' => null,
                        'approved_at' => null,
                    ])->save();
                }

                return [
                    'delivery_id' => $delivery->id,
                    'post_id' => $post->id,
                    'channel' => $delivery->channel,
                    'decision' => $decision,
                    'bound_revision' => (int) $post->review_revision,
                    'bound_content_hash' => $currentDigest,
                ];
            });
        });
    }
}
