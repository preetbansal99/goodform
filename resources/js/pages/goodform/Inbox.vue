<script setup lang="ts">
import { Head, Link } from '@inertiajs/vue3';
import { ref } from 'vue';

import { jsonHeaders } from '@/composables/useAgentNative';
import AppLayout from '@/layouts/AppLayout.vue';

interface DmRule {
    id: string;
    name: string;
    platform: string;
    trigger_event: string;
    keywords: string[];
    reply_template: string;
    hourly_cap: number;
    approval_mode: 'per_dm' | 'rule_approved';
    approved_at: string | null;
    rule_digest: string;
    active: boolean;
}

const props = withDefaults(
    defineProps<{
        conversations: {
            id: string;
            platform: string;
            channel_type: string;
            status: string;
            handle: string;
            country_code: string | null;
            private_reply_sent: boolean;
            ai_suggested_reply: string | null;
            last_inbound_at: string | null;
            messages_count: number;
            messages: { id: string; direction: string; body: string }[];
        }[];
        rules?: DmRule[];
    }>(),
    {
        rules: () => [],
    },
);

const rulesState = ref<DmRule[]>([...props.rules]);
const updatingRuleId = ref<string | null>(null);
const ruleError = ref('');

const toggleRuleApproval = async (rule: DmRule): Promise<void> => {
    if (updatingRuleId.value !== null) return;
    updatingRuleId.value = rule.id;
    ruleError.value = '';
    const nextMode =
        rule.approval_mode === 'rule_approved' ? 'per_dm' : 'rule_approved';
    try {
        const res = await fetch(
            `/api/v1/goodform/inbox/rules/${rule.id}/approval`,
            {
                method: 'PUT',
                headers: jsonHeaders(),
                body: JSON.stringify({ approval_mode: nextMode }),
            },
        );
        const json = await res.json();
        if (!res.ok) {
            throw new Error(json?.message ?? 'Could not update rule approval.');
        }
        rulesState.value = rulesState.value.map((r) =>
            r.id === rule.id
                ? {
                      ...r,
                      approval_mode: nextMode,
                      approved_at: json.data?.approved_at ?? null,
                      rule_digest: json.rule_digest ?? r.rule_digest,
                  }
                : r,
        );
    } catch (err) {
        ruleError.value =
            err instanceof Error
                ? err.message
                : 'Could not update rule approval.';
    } finally {
        updatingRuleId.value = null;
    }
};
</script>

<template>
    <AppLayout full-width>
        <Head title="Unified Social Inbox" />
        <div
            class="mx-auto flex w-full max-w-5xl flex-col gap-6 px-4 py-8 md:px-8"
        >
            <header class="flex items-center justify-between gap-4">
                <div>
                    <h1
                        class="font-heading text-3xl font-semibold tracking-tight"
                    >
                        Unified Social Inbox
                    </h1>
                    <p class="mt-1 text-sm text-muted-foreground">
                        Read recent conversations, review suggested replies, and
                        manage rule-level DM approvals.
                    </p>
                </div>
                <Link
                    href="/workspace/studio"
                    class="rounded-lg border px-3 py-1.5 text-xs font-medium hover:bg-muted"
                >
                    Back to Studio
                </Link>
            </header>

            <section
                v-if="rulesState.length > 0"
                class="space-y-3 rounded-xl border bg-card p-5"
                aria-label="DM Automation Rules"
            >
                <div class="flex items-center justify-between gap-2">
                    <div>
                        <h2 class="text-base font-semibold">
                            DM Automation Rules
                        </h2>
                        <p class="text-xs text-muted-foreground">
                            Approve a rule once for verified keyword matches, or
                            require manual per-DM approval.
                        </p>
                    </div>
                </div>
                <p v-if="ruleError" class="text-xs text-destructive" role="alert">
                    {{ ruleError }}
                </p>
                <div class="divide-y rounded-lg border">
                    <div
                        v-for="rule in rulesState"
                        :key="rule.id"
                        class="flex flex-wrap items-center justify-between gap-3 p-3.5 text-sm"
                    >
                        <div class="min-w-0 flex-1 space-y-1">
                            <div class="flex flex-wrap items-center gap-2">
                                <span class="font-medium">{{ rule.name }}</span>
                                <span
                                    class="rounded-full bg-muted px-2 py-0.5 text-[11px] uppercase"
                                    >{{ rule.platform }}</span
                                >
                                <span
                                    class="rounded-full px-2 py-0.5 text-[11px] font-medium"
                                    :class="
                                        rule.approval_mode === 'rule_approved'
                                            ? 'bg-emerald-500/15 text-emerald-700 dark:text-emerald-400'
                                            : 'bg-amber-500/15 text-amber-700 dark:text-amber-400'
                                    "
                                >
                                    {{
                                        rule.approval_mode === 'rule_approved'
                                            ? 'Rule pre-approved'
                                            : 'Per-DM approval'
                                    }}
                                </span>
                            </div>
                            <p class="truncate text-xs text-muted-foreground">
                                Keywords: {{ rule.keywords.join(', ') }} · Cap
                                {{ rule.hourly_cap }}/hr · Digest
                                {{ rule.rule_digest.slice(0, 10) }}
                            </p>
                        </div>
                        <button
                            type="button"
                            :disabled="updatingRuleId === rule.id"
                            class="rounded-lg border px-3 py-1.5 text-xs font-medium hover:bg-muted disabled:opacity-50"
                            @click="toggleRuleApproval(rule)"
                        >
                            {{
                                rule.approval_mode === 'rule_approved'
                                    ? 'Switch to per-DM'
                                    : 'Approve rule once'
                            }}
                        </button>
                    </div>
                </div>
            </section>

            <div
                v-if="conversations.length === 0"
                class="rounded-xl border border-dashed p-10 text-center text-sm text-muted-foreground"
            >
                No inbound comments, story mentions, or DMs captured yet.
            </div>

            <div v-else class="divide-y rounded-xl border bg-card">
                <div
                    v-for="item in conversations"
                    :key="item.id"
                    class="flex flex-col gap-2 p-4"
                >
                    <div class="flex items-center justify-between text-xs">
                        <span class="font-semibold uppercase"
                            >{{ item.platform }} · {{ item.channel_type }}</span
                        >
                        <span
                            class="rounded-full bg-muted px-2 py-0.5 capitalize"
                            >{{ item.status }}</span
                        >
                    </div>
                    <p class="text-sm font-medium">
                        {{ item.handle }}
                        <span
                            v-if="item.country_code"
                            class="text-xs text-muted-foreground"
                            >({{ item.country_code }})</span
                        >
                    </p>
                    <details v-if="item.messages.length">
                        <summary class="cursor-pointer text-sm">
                            Recent messages ({{ item.messages.length }} of
                            {{ item.messages_count }})
                        </summary>
                        <p
                            v-for="message in item.messages"
                            :key="message.id"
                            class="mt-2 text-sm break-words whitespace-pre-wrap"
                        >
                            <strong>{{
                                message.direction === 'inbound'
                                    ? item.handle
                                    : 'You'
                            }}</strong>
                            · {{ message.body }}
                        </p>
                    </details>
                    <p
                        v-if="item.ai_suggested_reply"
                        class="rounded-lg bg-muted/60 p-2.5 text-xs"
                    >
                        <span class="font-semibold"
                            >Suggested reply (awaiting human approval):</span
                        >
                        {{ item.ai_suggested_reply }}
                    </p>
                </div>
            </div>
        </div>
    </AppLayout>
</template>
