<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\Goodform;

use App\Actions\Goodform\EvaluateDmAutomation;
use App\Http\Controllers\Api\Controller;
use App\Models\DmAutomationRule;
use App\Models\InboxConversation;
use App\Models\InboxMessage;
use App\Models\SocialContact;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class InboxController extends Controller
{
    public function index(Request $request): JsonResponse
    {
        $workspace = $request->user()->currentWorkspace;
        $this->authorize('view', $workspace);

        return response()->json([
            'data' => InboxConversation::query()
                ->with(['contact', 'messages'])
                ->where('workspace_id', $workspace->id)
                ->latest('last_inbound_at')
                ->limit(50)
                ->get(),
        ]);
    }

    public function storeRule(Request $request): JsonResponse
    {
        $workspace = $request->user()->currentWorkspace;
        $this->authorize('update', $workspace);

        $validated = $request->validate([
            'name' => ['required', 'string', 'max:120'],
            'platform' => ['nullable', 'in:instagram,facebook,tiktok,x,linkedin'],
            'trigger_event' => ['nullable', 'in:comment_keyword,story_mention'],
            'keywords' => ['required', 'array', 'min:1'],
            'keywords.*' => ['string', 'max:64'],
            'reply_template' => ['required', 'string', 'max:1000'],
            'hourly_cap' => ['nullable', 'integer', 'min:1', 'max:750'],
            'require_human_approval' => ['nullable', 'boolean'],
            'approval_mode' => ['nullable', 'in:per_dm,rule_approved'],
        ]);

        $approvalMode = $validated['approval_mode'] ?? DmAutomationRule::APPROVAL_PER_DM;

        $rule = DmAutomationRule::create([
            'workspace_id' => $workspace->id,
            'name' => trim($validated['name']),
            'platform' => $validated['platform'] ?? 'instagram',
            'trigger_event' => $validated['trigger_event'] ?? 'comment_keyword',
            'keywords' => $validated['keywords'],
            'reply_template' => trim($validated['reply_template']),
            'hourly_cap' => min(EvaluateDmAutomation::META_HOURLY_HARD_CEILING, (int) ($validated['hourly_cap'] ?? EvaluateDmAutomation::DEFAULT_SAFE_HOURLY_CAP)),
            'require_human_approval' => $approvalMode !== DmAutomationRule::APPROVAL_RULE_APPROVED && (bool) ($validated['require_human_approval'] ?? true),
            'approval_mode' => $approvalMode,
            'approved_at' => $approvalMode === DmAutomationRule::APPROVAL_RULE_APPROVED ? now() : null,
            'approved_by_user_id' => $approvalMode === DmAutomationRule::APPROVAL_RULE_APPROVED ? $request->user()->id : null,
            'active' => true,
        ]);

        return response()->json(['data' => $rule], 201);
    }

    public function updateRuleApproval(Request $request, DmAutomationRule $rule): JsonResponse
    {
        $workspace = $request->user()->currentWorkspace;
        $this->authorize('update', $workspace);
        abort_unless($rule->workspace_id === $workspace->id, 404);

        $validated = $request->validate([
            'approval_mode' => ['required', 'in:per_dm,rule_approved'],
        ]);

        $isRuleApproved = $validated['approval_mode'] === DmAutomationRule::APPROVAL_RULE_APPROVED;

        $rule->forceFill([
            'approval_mode' => $validated['approval_mode'],
            'require_human_approval' => ! $isRuleApproved,
            'approved_at' => $isRuleApproved ? now() : null,
            'approved_by_user_id' => $isRuleApproved ? $request->user()->id : null,
        ])->save();

        return response()->json([
            'data' => $rule->fresh(),
            'rule_digest' => $rule->ruleDigest(),
        ]);
    }

    public function evaluateInbound(Request $request, EvaluateDmAutomation $evaluator): JsonResponse
    {
        $workspace = $request->user()->currentWorkspace;
        $this->authorize('update', $workspace);

        $validated = $request->validate([
            'platform' => ['required', 'in:instagram,facebook,tiktok,x,linkedin'],
            'channel_type' => ['required', 'in:comment,dm,story_mention'],
            'external_thread_id' => ['required', 'string', 'max:191'],
            'contact_external_id' => ['required', 'string', 'max:191'],
            'contact_handle' => ['nullable', 'string', 'max:191'],
            'country_code' => ['nullable', 'string', 'max:8'],
            'body' => ['required', 'string', 'max:2000'],
        ]);

        $contact = SocialContact::firstOrCreate(
            [
                'workspace_id' => $workspace->id,
                'platform' => $validated['platform'],
                'external_id' => $validated['contact_external_id'],
            ],
            [
                'handle' => $validated['contact_handle'] ?? null,
                'country_code' => $validated['country_code'] ?? null,
            ],
        );

        $conversation = InboxConversation::firstOrCreate(
            [
                'workspace_id' => $workspace->id,
                'platform' => $validated['platform'],
                'external_thread_id' => $validated['external_thread_id'],
            ],
            [
                'social_contact_id' => $contact->id,
                'channel_type' => $validated['channel_type'],
                'status' => 'open',
                'last_inbound_at' => now(),
            ],
        );

        InboxMessage::create([
            'workspace_id' => $workspace->id,
            'inbox_conversation_id' => $conversation->id,
            'direction' => 'inbound',
            'delivery_kind' => $validated['channel_type'],
            'body' => $validated['body'],
            'human_approved' => true,
            'sent_at' => now(),
        ]);

        $evaluation = $evaluator->evaluate(
            workspace: $workspace,
            conversation: $conversation->load('contact'),
            inboundText: $validated['body'],
            contactCountryCode: $validated['country_code'] ?? null,
        );

        if ($evaluation['allowed'] && $evaluation['draft_reply'] !== null) {
            $conversation->forceFill(['ai_suggested_reply' => $evaluation['draft_reply']])->save();
        }

        return response()->json([
            'conversation_id' => $conversation->id,
            'data' => $evaluation,
        ]);
    }

    public function sendReply(
        Request $request,
        InboxConversation $conversation,
        \App\Actions\Goodform\SendMetaInboxReply $sender,
    ): JsonResponse {
        $workspace = $request->user()->currentWorkspace;
        $this->authorize('update', $workspace);
        abort_unless($conversation->workspace_id === $workspace->id, 404);

        $validated = $request->validate([
            'body' => ['required', 'string', 'max:2000'],
        ]);

        return response()->json([
            'data' => $sender->handle(
                conversation: $conversation->load('contact'),
                approver: $request->user(),
                body: $validated['body'],
            ),
        ]);
    }
}
