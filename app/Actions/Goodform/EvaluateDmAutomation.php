<?php

declare(strict_types=1);

namespace App\Actions\Goodform;

use App\Models\DmAutomationRule;
use App\Models\InboxConversation;
use App\Models\InboxMessage;
use App\Models\Workspace;
use Illuminate\Support\Str;

final class EvaluateDmAutomation
{
    public const int META_HOURLY_HARD_CEILING = 750;
    public const int DEFAULT_SAFE_HOURLY_CAP = 250;
    public const int META_DM_WINDOW_HOURS = 24;
    public const int META_PRIVATE_REPLY_WINDOW_DAYS = 7;

    /** @var list<string> */
    public const array TIKTOK_DM_RESTRICTED_REGIONS = [
        'US', 'GB', 'UK',
        'AT', 'BE', 'BG', 'HR', 'CY', 'CZ', 'DK', 'EE', 'FI', 'FR', 'DE', 'GR',
        'HU', 'IS', 'IE', 'IT', 'LV', 'LI', 'LT', 'LU', 'MT', 'NL', 'NO', 'PL',
        'PT', 'RO', 'SK', 'SI', 'ES', 'SE',
    ];

    /**
     * Evaluate whether an inbound comment/DM/story mention can trigger a compliant automated or human-gated reply.
     *
     * @return array{
     *   allowed: bool,
     *   policy_reason: string,
     *   matched_rule_id: ?string,
     *   requires_human_approval: bool,
     *   draft_reply: ?string,
     *   hourly_sent: int,
     *   hourly_cap: int
     * }
     */
    public function evaluate(
        Workspace $workspace,
        InboxConversation $conversation,
        string $inboundText,
        ?string $contactCountryCode = null,
    ): array {
        $platform = strtolower($conversation->platform);
        $country = strtoupper((string) ($contactCountryCode ?: $conversation->contact?->country_code ?: ''));

        // TikTok DM API restriction in US/UK/EEA
        if ($platform === 'tiktok' && $country !== '' && in_array($country, self::TIKTOK_DM_RESTRICTED_REGIONS, true)) {
            return $this->blocked("TikTok DM automation is geo-restricted for region {$country} (US/UK/EEA).", 0, self::DEFAULT_SAFE_HOURLY_CAP);
        }

        // Meta 1 private reply per comment cap
        if ($conversation->channel_type === 'comment' && $conversation->private_reply_sent) {
            return $this->blocked('Meta policy allows at most 1 private reply per comment.', 0, self::DEFAULT_SAFE_HOURLY_CAP);
        }

        // Meta 24h DM window / 7d private reply window
        if ($conversation->last_inbound_at !== null) {
            if ($conversation->channel_type === 'dm' && $conversation->last_inbound_at->lt(now()->subHours(self::META_DM_WINDOW_HOURS))) {
                return $this->blocked('Meta 24-hour standard DM messaging window has expired.', 0, self::DEFAULT_SAFE_HOURLY_CAP);
            }

            if ($conversation->channel_type === 'comment' && $conversation->last_inbound_at->lt(now()->subDays(self::META_PRIVATE_REPLY_WINDOW_DAYS))) {
                return $this->blocked('Meta 7-day private reply window for this comment has expired.', 0, self::DEFAULT_SAFE_HOURLY_CAP);
            }
        }

        $rules = DmAutomationRule::query()
            ->where('workspace_id', $workspace->id)
            ->where('platform', $platform)
            ->where('active', true)
            ->get();

        $matched = null;
        $needleSource = Str::lower($inboundText);

        foreach ($rules as $rule) {
            if ($rule->trigger_event === 'story_mention' && $conversation->channel_type === 'story_mention') {
                $matched = $rule;
                break;
            }

            foreach ((array) $rule->keywords as $keyword) {
                $kw = Str::lower(trim((string) $keyword));
                if ($kw !== '' && Str::contains($needleSource, $kw)) {
                    $matched = $rule;
                    break 2;
                }
            }
        }

        if ($matched === null) {
            return $this->blocked('No active automation rule matched inbound text.', 0, self::DEFAULT_SAFE_HOURLY_CAP);
        }

        $hourlyCap = min(self::META_HOURLY_HARD_CEILING, max(1, (int) $matched->hourly_cap));
        $hourlySent = InboxMessage::query()
            ->where('workspace_id', $workspace->id)
            ->where('direction', 'outbound')
            ->where('sent_at', '>=', now()->subHour())
            ->count();

        if ($hourlySent >= $hourlyCap) {
            return $this->blocked("Hourly DM pacing cap reached ({$hourlySent}/{$hourlyCap}).", $hourlySent, $hourlyCap);
        }

        $requiresApproval = $matched->isRuleApproved()
            ? false
            : (bool) $matched->require_human_approval;

        return [
            'allowed' => true,
            'policy_reason' => $matched->isRuleApproved()
                ? 'Compliant with platform messaging window, hourly cap, and pre-approved rule.'
                : 'Compliant with platform messaging window and hourly pacing cap.',
            'matched_rule_id' => $matched->id,
            'approval_mode' => $matched->approval_mode ?? DmAutomationRule::APPROVAL_PER_DM,
            'requires_human_approval' => $requiresApproval,
            'draft_reply' => $matched->reply_template,
            'hourly_sent' => $hourlySent,
            'hourly_cap' => $hourlyCap,
        ];
    }

    /**
     * @return array{allowed: false, policy_reason: string, matched_rule_id: null, requires_human_approval: true, draft_reply: null, hourly_sent: int, hourly_cap: int}
     */
    private function blocked(string $reason, int $hourlySent, int $hourlyCap): array
    {
        return [
            'allowed' => false,
            'policy_reason' => $reason,
            'matched_rule_id' => null,
            'requires_human_approval' => true,
            'draft_reply' => null,
            'hourly_sent' => $hourlySent,
            'hourly_cap' => $hourlyCap,
        ];
    }
}
