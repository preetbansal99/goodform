<?php

declare(strict_types=1);

namespace App\AgentNative;

use Illuminate\Support\Facades\Http;

final class ApprovalBotSender
{
    /**
     * Deliver an ApprovalBotDispatcher card payload to Slack, Telegram, or WhatsApp Cloud API.
     *
     * @param  array{channel: string, payload: array<string, mixed>, opaque_approval_id: string}  $card
     * @return array{delivered: bool, channel: string, status_code: ?int, external_message_id: ?string, reason: ?string}
     */
    public function send(array $card, ?string $target = null): array
    {
        return match ($card['channel']) {
            'slack' => $this->sendSlack($card['payload'], $target),
            'telegram' => $this->sendTelegram($card['payload'], $target),
            'whatsapp' => $this->sendWhatsApp($card['payload'], $target),
            default => [
                'delivered' => false,
                'channel' => $card['channel'],
                'status_code' => null,
                'external_message_id' => null,
                'reason' => 'Unsupported approval bot channel.',
            ],
        };
    }

    /**
     * @param  array<string, mixed>  $payload
     * @return array{delivered: bool, channel: string, status_code: ?int, external_message_id: ?string, reason: ?string}
     */
    private function sendSlack(array $payload, ?string $channelId): array
    {
        $token = (string) config('services.slack.notifications.bot_user_oauth_token', '');
        $channel = $channelId ?: (string) config('services.slack.notifications.channel', '');

        if ($token === '' || $channel === '') {
            return $this->unconfigured('slack', 'Configure SLACK_BOT_USER_OAUTH_TOKEN and SLACK_BOT_USER_DEFAULT_CHANNEL.');
        }

        $response = Http::timeout(8)
            ->withToken($token)
            ->post('https://slack.com/api/chat.postMessage', [
                'channel' => $channel,
                'text' => 'Goodform Post Approval Needed',
                'blocks' => $payload['blocks'] ?? [],
            ]);

        $json = $response->json();
        $ok = $response->successful() && (bool) ($json['ok'] ?? false);

        return [
            'delivered' => $ok,
            'channel' => 'slack',
            'status_code' => $response->status(),
            'external_message_id' => is_string($json['ts'] ?? null) ? $json['ts'] : null,
            'reason' => $ok ? null : (string) ($json['error'] ?? 'Slack API rejected the message.'),
        ];
    }

    /**
     * @param  array<string, mixed>  $payload
     * @return array{delivered: bool, channel: string, status_code: ?int, external_message_id: ?string, reason: ?string}
     */
    private function sendTelegram(array $payload, ?string $chatId): array
    {
        $botToken = (string) config('services.telegram_bot.token', '');
        $resolvedChatId = $chatId ?: (string) config('services.telegram_bot.default_chat_id', '');

        if ($botToken === '' || $resolvedChatId === '') {
            return $this->unconfigured('telegram', 'Configure TELEGRAM_BOT_TOKEN and TELEGRAM_APPROVAL_CHAT_ID.');
        }

        $response = Http::timeout(8)->post(
            "https://api.telegram.org/bot{$botToken}/sendMessage",
            [
                'chat_id' => $resolvedChatId,
                'text' => (string) ($payload['text'] ?? 'Goodform Approval'),
                'reply_markup' => $payload['reply_markup'] ?? null,
            ],
        );

        $json = $response->json();
        $ok = $response->successful() && (bool) ($json['ok'] ?? false);

        return [
            'delivered' => $ok,
            'channel' => 'telegram',
            'status_code' => $response->status(),
            'external_message_id' => isset($json['result']['message_id']) ? (string) $json['result']['message_id'] : null,
            'reason' => $ok ? null : (string) ($json['description'] ?? 'Telegram API rejected the message.'),
        ];
    }

    /**
     * @param  array<string, mixed>  $payload
     * @return array{delivered: bool, channel: string, status_code: ?int, external_message_id: ?string, reason: ?string}
     */
    private function sendWhatsApp(array $payload, ?string $recipientPhone): array
    {
        $accessToken = (string) config('services.whatsapp_cloud.access_token', '');
        $phoneNumberId = (string) config('services.whatsapp_cloud.phone_number_id', '');
        $to = $recipientPhone ?: (string) config('services.whatsapp_cloud.default_recipient', '');

        if ($accessToken === '' || $phoneNumberId === '' || $to === '') {
            return $this->unconfigured('whatsapp', 'Configure WHATSAPP_CLOUD_ACCESS_TOKEN, WHATSAPP_CLOUD_PHONE_NUMBER_ID, and recipient phone.');
        }

        $response = Http::timeout(8)
            ->withToken($accessToken)
            ->post("https://graph.facebook.com/v22.0/{$phoneNumberId}/messages", [
                'messaging_product' => 'whatsapp',
                'to' => $to,
                'type' => 'interactive',
                'interactive' => $payload['interactive'] ?? [],
            ]);

        $json = $response->json();
        $ok = $response->successful();

        return [
            'delivered' => $ok,
            'channel' => 'whatsapp',
            'status_code' => $response->status(),
            'external_message_id' => is_string($json['messages'][0]['id'] ?? null) ? $json['messages'][0]['id'] : null,
            'reason' => $ok ? null : (string) ($json['error']['message'] ?? 'WhatsApp Cloud API rejected the message.'),
        ];
    }

    /**
     * @return array{delivered: false, channel: string, status_code: null, external_message_id: null, reason: string}
     */
    private function unconfigured(string $channel, string $reason): array
    {
        return [
            'delivered' => false,
            'channel' => $channel,
            'status_code' => null,
            'external_message_id' => null,
            'reason' => $reason,
        ];
    }
}
