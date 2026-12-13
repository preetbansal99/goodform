<script setup lang="ts">
import { Head, Link } from '@inertiajs/vue3';

import AppLayout from '@/layouts/AppLayout.vue';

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
}>();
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
                        Read recent conversations and review suggested replies.
                    </p>
                </div>
                <Link
                    href="/workspace/studio"
                    class="rounded-lg border px-3 py-1.5 text-xs font-medium hover:bg-muted"
                >
                    Back to Studio
                </Link>
            </header>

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
