<?php

declare(strict_types=1);

namespace App\Actions\Goodform;

use App\Models\InboxConversation;
use App\Models\InboxMessage;
use App\Models\User;
use Illuminate\Support\Facades\Http;
use Illuminate\Validation\ValidationException;

final class SendMetaInboxReply
{
    /**
     * Send a human-approved DM or Instagram Comment Private Reply via Meta Graph API.
     *
     * @return array{sent: bool, message_id: string, external_message_id: ?string, reason: ?string}
     */
    public function handle(
        InboxConversation $conversation,
        User $approver,
        string $body,
        ?string $accessToken = null,
        ?string $igAccountId = null,
    ): array {
        $body = trim($body);
        if ($body === '') {
            throw ValidationException::withMessages(['body' => 'Reply body cannot be empty.']);
        }

        if ($conversation->channel_type === 'comment' && $conversation->private_reply_sent) {
            throw ValidationException::withMessages([
                'conversation' => 'Meta policy allows at most 1 private reply per comment.',
            ]);
        }

        if ($conversation->last_inbound_at !== null) {
            if ($conversation->channel_type === 'dm' && $conversation->last_inbound_at->lt(now()->subHours(EvaluateDmAutomation::META_DM_WINDOW_HOURS))) {
                throw ValidationException::withMessages(['conversation' => 'Meta 24-hour DM window has expired.']);
            }
            if ($conversation->channel_type === 'comment' && $conversation->last_inbound_at->lt(now()->subDays(EvaluateDmAutomation::META_PRIVATE_REPLY_WINDOW_DAYS))) {
                throw ValidationException::withMessages(['conversation' => 'Meta 7-day private reply window has expired.']);
            }
        }

        $deliveryKind = $conversation->channel_type === 'comment' ? 'private_reply' : 'dm';
        $message = InboxMessage::create([
            'workspace_id' => $conversation->workspace_id,
            'inbox_conversation_id' => $conversation->id,
            'direction' => 'outbound',
            'delivery_kind' => $deliveryKind,
            'body' => $body,
            'human_approved' => true,
            'approved_by' => $approver->id,
            'sent_at' => null,
        ]);

        $token = $accessToken ?: (string) config('services.meta_webhook.page_access_token', '');
        $accountId = $igAccountId ?: (string) config('services.meta_webhook.ig_account_id', '');

        if ($token === '' || $accountId === '') {
            return [
                'sent' => false,
                'message_id' => $message->id,
                'external_message_id' => null,
                'reason' => 'Human-approved reply queued locally; configure META_PAGE_ACCESS_TOKEN and META_IG_ACCOUNT_ID for live Graph delivery.',
            ];
        }

        $recipient = $deliveryKind === 'private_reply'
            ? ['comment_id' => $conversation->external_thread_id]
            : ['id' => (string) ($conversation->contact?->external_id ?? $conversation->external_thread_id)];

        $response = Http::timeout(8)
            ->withToken($token)
            ->post("https://graph.facebook.com/v22.0/{$accountId}/messages", [
                'recipient' => $recipient,
                'message' => ['text' => $body],
            ]);

        $json = $response->json();
        $ok = $response->successful();

        if ($ok) {
            $message->forceFill(['sent_at' => now()])->save();
            if ($deliveryKind === 'private_reply') {
                $conversation->forceFill(['private_reply_sent' => true])->save();
            }
        }

        return [
            'sent' => $ok,
            'message_id' => $message->id,
            'external_message_id' => is_string($json['message_id'] ?? null) ? $json['message_id'] : null,
            'reason' => $ok ? null : (string) ($json['error']['message'] ?? 'Meta Graph API rejected the reply.'),
        ];
    }
}
