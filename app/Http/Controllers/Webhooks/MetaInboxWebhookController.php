<?php

declare(strict_types=1);

namespace App\Http\Controllers\Webhooks;

use App\Actions\Goodform\EvaluateDmAutomation;
use App\Http\Controllers\Controller;
use App\Models\InboxConversation;
use App\Models\InboxMessage;
use App\Models\SocialAccount;
use App\Models\SocialContact;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;

class MetaInboxWebhookController extends Controller
{
    public function verify(Request $request): Response
    {
        $expectedToken = (string) config('services.meta_webhook.verify_token', '');
        $mode = (string) $request->query('hub_mode', $request->query('hub.mode', ''));
        $token = (string) $request->query('hub_verify_token', $request->query('hub.verify_token', ''));
        $challenge = (string) $request->query('hub_challenge', $request->query('hub.challenge', ''));

        if ($expectedToken !== '' && $mode === 'subscribe' && hash_equals($expectedToken, $token)) {
            return response($challenge, 200, ['Content-Type' => 'text/plain']);
        }

        return response('Forbidden', 403);
    }

    public function handle(Request $request, EvaluateDmAutomation $evaluator): JsonResponse
    {
        $appSecret = (string) config('services.meta_webhook.app_secret', '');
        if ($appSecret !== '') {
            $signature = (string) $request->header('X-Hub-Signature-256', '');
            $expected = 'sha256='.hash_hmac('sha256', $request->getContent(), $appSecret);
            if (! hash_equals($expected, $signature)) {
                return response()->json(['error' => 'Invalid Meta webhook signature.'], 401);
            }
        }

        $entries = (array) $request->input('entry', []);
        $ingested = 0;

        foreach ($entries as $entry) {
            if (! is_array($entry)) {
                continue;
            }

            $accountExternalId = (string) ($entry['id'] ?? '');
            $socialAccount = SocialAccount::query()
                ->where('platform_user_id', $accountExternalId)
                ->first();

            if ($socialAccount === null) {
                continue;
            }

            foreach ((array) ($entry['changes'] ?? []) as $change) {
                $field = (string) ($change['field'] ?? '');
                $value = (array) ($change['value'] ?? []);
                $text = trim((string) ($value['text'] ?? $value['message'] ?? ''));
                $threadId = (string) ($value['id'] ?? '');
                $senderId = (string) ($value['from']['id'] ?? 'unknown');
                $senderHandle = is_string($value['from']['username'] ?? null) ? $value['from']['username'] : null;

                if ($text === '' || $threadId === '') {
                    continue;
                }

                $channelType = $field === 'mentions' ? 'story_mention' : 'comment';

                $contact = SocialContact::firstOrCreate(
                    [
                        'workspace_id' => $socialAccount->workspace_id,
                        'platform' => 'instagram',
                        'external_id' => $senderId,
                    ],
                    ['handle' => $senderHandle],
                );

                $conversation = InboxConversation::firstOrCreate(
                    [
                        'workspace_id' => $socialAccount->workspace_id,
                        'platform' => 'instagram',
                        'external_thread_id' => $threadId,
                    ],
                    [
                        'social_account_id' => $socialAccount->id,
                        'social_contact_id' => $contact->id,
                        'channel_type' => $channelType,
                        'status' => 'open',
                        'last_inbound_at' => now(),
                    ],
                );

                InboxMessage::create([
                    'workspace_id' => $socialAccount->workspace_id,
                    'inbox_conversation_id' => $conversation->id,
                    'direction' => 'inbound',
                    'delivery_kind' => $channelType,
                    'body' => $text,
                    'human_approved' => true,
                    'sent_at' => now(),
                ]);

                $eval = $evaluator->evaluate($socialAccount->workspace, $conversation->load('contact'), $text);
                if ($eval['allowed'] && $eval['draft_reply'] !== null) {
                    $conversation->forceFill(['ai_suggested_reply' => $eval['draft_reply']])->save();
                }

                $ingested++;
            }
        }

        return response()->json(['status' => 'ok', 'ingested' => $ingested]);
    }
}
