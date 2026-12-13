<script setup lang="ts">
import { IconBolt, IconCheck, IconPhoto, IconX } from '@tabler/icons-vue';
import { computed, reactive, ref } from 'vue';

import { Button } from '@/components/ui/button';
import { Textarea } from '@/components/ui/textarea';
import { jsonHeaders } from '@/composables/useAgentNative';
import { openPostComposer } from '@/composables/useGlobalPostComposer';
import {
    visualToPngFile,
    type GeneratedVisualsResponse,
} from '@/lib/aiVisuals';
import { useAgentRunStore } from '@/stores/useAgentRunStore';

const store = useAgentRunStore();
const expandedEvents = reactive<Record<string, boolean>>({});
const generatingVisuals = ref(false);
const visualError = ref('');

const pendingConsentSteps = computed(() =>
    (store.activeRun.value?.steps ?? []).filter(
        (step) => step.status === 'awaiting_consent',
    ),
);

const contentIdea = computed(() => {
    const idea = store.activeRun.value?.result?.idea;
    if (
        typeof idea !== 'object' ||
        idea === null ||
        !('title' in idea) ||
        !('body' in idea) ||
        typeof idea.title !== 'string' ||
        typeof idea.body !== 'string'
    ) {
        return null;
    }
    return {
        title: idea.title,
        body: idea.body,
        sources:
            'sources' in idea && Array.isArray(idea.sources)
                ? idea.sources.filter((s) => typeof s?.excerpt === 'string')
                : [],
    };
});

const toggleExpanded = (eventId: string): void => {
    expandedEvents[eventId] = !expandedEvents[eventId];
};

const openIdeaWithVisuals = async (idea: { title: string; body: string }): Promise<void> => {
    if (generatingVisuals.value) return;
    generatingVisuals.value = true;
    visualError.value = '';
    try {
        const res = await fetch('/posts/ai/visuals', {
            method: 'POST',
            headers: jsonHeaders(),
            body: JSON.stringify({
                caption: idea.body,
                prompt: idea.title,
                vibe: 'editorial',
                aspect_ratio: '4:5',
                count: 3,
                chatgpt_consent: true,
            }),
        });
        const data = (await res.json()) as Partial<GeneratedVisualsResponse> & {
            message?: string;
        };
        if (!res.ok || !Array.isArray(data.images)) {
            throw new Error(data.message || 'Could not generate visuals right now.');
        }
        const files = await Promise.all(
            data.images.map((item, idx) => visualToPngFile(item, idx)),
        );
        openPostComposer({
            draft: {
                content: idea.body,
                media: [],
                label_ids: [],
                scheduled_at: null,
                files,
            },
        });
        store.closeDrawer();
    } catch (err) {
        visualError.value =
            err instanceof Error ? err.message : 'Could not generate visuals right now.';
    } finally {
        generatingVisuals.value = false;
    }
};

const statusBadgeClass = (status: string): string => {
    switch (status) {
        case 'completed':
            return 'bg-emerald-500/15 text-emerald-600 dark:text-emerald-400';
        case 'running':
        case 'queued':
            return 'bg-sky-500/15 text-sky-600 dark:text-sky-400';
        case 'awaiting_consent':
            return 'bg-amber-500/15 text-amber-600 dark:text-amber-400';
        case 'failed':
        case 'timed_out':
            return 'bg-rose-500/15 text-rose-600 dark:text-rose-400';
        default:
            return 'bg-muted text-muted-foreground';
    }
};
</script>

<template>
    <div
        v-if="store.drawerOpen.value && store.activeRun.value"
        class="fixed inset-y-0 right-0 z-50 flex w-full max-w-md flex-col border-l border-border bg-card shadow-xl"
        data-testid="agent-run-drawer"
    >
        <div
            class="flex items-center justify-between border-b border-border px-4 py-3"
        >
            <div class="flex min-w-0 items-center gap-2">
                <IconBolt class="size-4 shrink-0 text-primary" />
                <div class="min-w-0">
                    <p class="truncate text-sm font-semibold text-foreground">
                        {{ store.activeRun.value.agent_type }}
                    </p>
                    <p class="text-xs text-muted-foreground">
                        Transport: {{ store.transport }}
                    </p>
                </div>
            </div>
            <div class="flex items-center gap-2">
                <span
                    class="rounded-full px-2 py-0.5 text-xs font-medium"
                    :class="statusBadgeClass(store.activeRun.value.status)"
                    data-testid="agent-run-status"
                >
                    {{ store.activeRun.value.status }}
                </span>
                <Button
                    variant="ghost"
                    size="icon"
                    data-testid="agent-run-drawer-close"
                    @click="store.closeDrawer()"
                >
                    <IconX class="size-4" />
                </Button>
            </div>
        </div>

        <div class="border-b border-border px-4 py-3 text-xs">
            <p class="font-medium text-foreground">
                {{ store.activeRun.value.goal }}
            </p>
            <div class="mt-2 flex flex-wrap gap-3 text-muted-foreground">
                <span>
                    Steps: {{ store.activeRun.value.current_step }}/{{
                        store.activeRun.value.max_steps
                    }}
                </span>
                <span>
                    Tokens:
                    {{
                        store.activeRun.value.prompt_tokens +
                        store.activeRun.value.completion_tokens
                    }}/{{ store.activeRun.value.token_budget }}
                </span>
            </div>
        </div>

        <div class="flex-1 space-y-3 overflow-y-auto px-4 py-3">
            <p
                v-if="
                    store.activeRun.value.error_message ||
                    store.errorMessage.value
                "
                class="text-sm text-destructive"
                role="alert"
            >
                {{
                    store.activeRun.value.error_message ||
                    store.errorMessage.value
                }}
            </p>
            <section
                v-if="contentIdea"
                class="space-y-2 rounded-lg border border-border p-3"
                aria-label="Content suggestion"
            >
                <h2 class="text-sm font-semibold text-foreground">
                    {{ contentIdea.title }}
                </h2>
                <p class="text-sm whitespace-pre-wrap text-muted-foreground">
                    {{ contentIdea.body }}
                </p>
                <details
                    v-if="contentIdea.sources.length"
                    class="text-xs text-muted-foreground"
                >
                    <summary class="cursor-pointer">
                        Source posts ({{ contentIdea.sources.length }})
                    </summary>
                    <p
                        class="mt-2"
                        v-for="source in contentIdea.sources"
                        :key="source.id"
                    >
                        {{ source.published_at?.slice(0, 10) }} ·
                        {{ source.excerpt }}
                    </p>
                </details>
                <div
                    v-if="
                        store.activeRun.value.agent_type === 'draft_assistant'
                    "
                    class="flex flex-wrap items-center gap-2"
                >
                    <Button
                        variant="outline"
                        size="sm"
                        @click="
                            openPostComposer({
                                draft: {
                                    content: contentIdea.body,
                                    media: [],
                                    label_ids: [],
                                    scheduled_at: null,
                                },
                            });
                            store.closeDrawer();
                        "
                        >Open in composer</Button
                    >
                    <Button
                        size="sm"
                        :disabled="generatingVisuals"
                        @click="openIdeaWithVisuals(contentIdea)"
                    >
                        <IconPhoto class="me-1 size-3.5" />
                        {{ generatingVisuals ? 'Generating…' : 'With visuals' }}
                    </Button>
                </div>
                <p v-if="visualError" class="text-xs text-destructive" role="alert">
                    {{ visualError }}
                </p>
            </section>
            <div
                v-if="pendingConsentSteps.length > 0"
                class="space-y-3 rounded-lg border border-amber-500/40 bg-amber-500/5 p-3"
                data-testid="agent-run-consent-panel"
            >
                <div
                    v-for="step in pendingConsentSteps"
                    :key="step.id"
                    class="space-y-2"
                >
                    <p
                        v-if="step.tool_name === 'chatgpt-idea-generation'"
                        class="text-sm text-foreground"
                    >
                        Send this goal to ChatGPT using the context permissions
                        in Settings.
                    </p>
                    <p v-else class="text-xs font-semibold text-foreground">
                        Tool consent required:
                        {{ step.tool_name ?? 'tool_call' }}
                    </p>
                    <Textarea
                        v-if="step.tool_name !== 'chatgpt-idea-generation'"
                        :model-value="
                            store.getConsentDraft(
                                store.activeRun.value.id,
                                step.tool_call_id ?? step.id,
                            ).note
                        "
                        placeholder="Optional note for this tool step..."
                        rows="2"
                        :data-testid="`agent-consent-note-${step.id}`"
                        @update:model-value="
                            store.setConsentNote(
                                store.activeRun.value.id,
                                step.tool_call_id ?? step.id,
                                String($event ?? ''),
                            )
                        "
                    />
                    <div class="flex items-center gap-2">
                        <Button
                            size="sm"
                            :data-testid="`agent-consent-approve-${step.id}`"
                            @click="
                                store.submitConsent(
                                    store.activeRun.value.id,
                                    step.id,
                                    step.tool_call_id ?? step.id,
                                    true,
                                )
                            "
                        >
                            <IconCheck class="me-1 size-3.5" />
                            {{
                                step.tool_name === 'chatgpt-idea-generation'
                                    ? 'Generate with ChatGPT'
                                    : 'Approve step'
                            }}
                        </Button>
                        <Button
                            size="sm"
                            variant="outline"
                            :data-testid="`agent-consent-deny-${step.id}`"
                            @click="
                                store.submitConsent(
                                    store.activeRun.value.id,
                                    step.id,
                                    step.tool_call_id ?? step.id,
                                    false,
                                )
                            "
                        >
                            Deny
                        </Button>
                    </div>
                </div>
            </div>

            <div
                v-if="store.streamingText.value"
                class="rounded-lg border border-border bg-muted/40 p-3 text-xs whitespace-pre-wrap text-foreground"
                data-testid="agent-run-stream"
            >
                {{ store.streamingText.value }}
            </div>

            <ol class="space-y-2" data-testid="agent-run-events">
                <li
                    v-for="evt in store.activeEvents.value"
                    :key="evt.id"
                    class="rounded-lg border border-border p-2.5 text-xs"
                >
                    <div class="flex items-center justify-between gap-2">
                        <span class="font-mono font-medium text-foreground">
                            #{{ evt.seq }} {{ evt.event_type }}
                        </span>
                        <button
                            type="button"
                            class="text-muted-foreground underline hover:text-foreground"
                            @click="toggleExpanded(evt.id)"
                        >
                            {{ expandedEvents[evt.id] ? 'Hide' : 'Details' }}
                        </button>
                    </div>
                    <p
                        v-if="typeof evt.payload?.summary === 'string'"
                        class="mt-1 text-muted-foreground"
                    >
                        {{ evt.payload.summary }}
                    </p>
                    <pre
                        v-if="expandedEvents[evt.id]"
                        class="mt-2 overflow-x-auto rounded bg-muted p-2 font-mono text-[11px]"
                        >{{ JSON.stringify(evt.payload, null, 2) }}</pre
                    >
                </li>
            </ol>
        </div>

        <div
            v-if="!store.isTerminal(store.activeRun.value.status)"
            class="flex items-center justify-end border-t border-border px-4 py-3"
        >
            <Button
                variant="destructive"
                size="sm"
                data-testid="agent-run-cancel"
                @click="store.cancelRun(store.activeRun.value.id)"
            >
                Cancel run
            </Button>
        </div>
    </div>
</template>
