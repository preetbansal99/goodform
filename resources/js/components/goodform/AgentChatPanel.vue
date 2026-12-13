<script setup lang="ts">
import { usePage } from '@inertiajs/vue3';
import { onMounted, ref, watch } from 'vue';

import {
    delegateToSpecialist,
    useApplicationState,
} from '@/composables/useAgentNative';
import { useAgentRunStore } from '@/stores/useAgentRunStore';

const page = usePage();
const runStore = useAgentRunStore();
const navigationState = useApplicationState('navigation');

const isOpen = ref(false);
const specialist = ref('brain_strategist');
const goal = ref('');
const submitting = ref(false);
const statusMessage = ref<string | null>(null);

const specialistOptions = [
    { key: 'brain_strategist', label: 'Brain Strategist' },
    { key: 'trend_researcher', label: 'Trend Researcher' },
    { key: 'draft_assistant', label: 'Draft Assistant' },
    { key: 'audience_analyst', label: 'Audience Analyst' },
];

async function syncCurrentRoute(): Promise<void> {
    if (typeof window === 'undefined') {
        return;
    }

    await navigationState.sync({
        url: page.url,
        component: page.component,
        title: document.title,
    });
}

async function openPanel(): Promise<void> {
    isOpen.value = true;
    statusMessage.value = null;
    await syncCurrentRoute();
}

async function submitGoal(): Promise<void> {
    const trimmed = goal.value.trim();
    if (!trimmed || submitting.value) {
        return;
    }

    submitting.value = true;
    statusMessage.value = null;

    try {
        await syncCurrentRoute();
        const delegated = await delegateToSpecialist({
            specialist: specialist.value,
            goal: trimmed,
            input: {
                route: page.url,
                component: page.component,
                generate_content: true,
                channel_id: (
                    page.props.instagram as { id?: string } | undefined
                )?.id,
            },
        });

        goal.value = '';
        statusMessage.value = null;
        await runStore.openDrawer(delegated.id);
    } catch (error) {
        statusMessage.value =
            error instanceof Error
                ? error.message
                : 'Could not start the agent run.';
    } finally {
        submitting.value = false;
    }
}

watch(
    () => page.url,
    () => {
        if (isOpen.value) {
            void syncCurrentRoute();
        }
    },
);

onMounted(() => {
    void syncCurrentRoute();
});
</script>

<template>
    <div v-if="page.component !== 'goodform/Chat'" class="fixed right-4 bottom-4 z-40 flex flex-col items-end gap-2">
        <section
            v-if="isOpen"
            class="w-96 max-w-[calc(100vw-2rem)] rounded-xl border border-border bg-card shadow-xl"
            aria-label="Agent-Native Chat Panel"
        >
            <header
                class="flex items-center justify-between border-b border-border px-4 py-3"
            >
                <div>
                    <h2 class="text-sm font-semibold text-foreground">
                        Goodform Agent
                    </h2>
                    <p class="text-xs text-muted-foreground">
                        {{
                            page.props.chatGptPermissions?.ideas
                                ? 'Using workspace history and brand'
                                : 'Using your goal'
                        }}
                    </p>
                </div>
                <button
                    type="button"
                    class="rounded-md px-2 py-1 text-xs text-muted-foreground hover:bg-muted hover:text-foreground"
                    @click="isOpen = false"
                >
                    Close
                </button>
            </header>

            <form class="space-y-3 p-4" @submit.prevent="submitGoal">
                <div class="space-y-1">
                    <label
                        class="text-xs font-medium text-muted-foreground"
                        for="agent-native-specialist"
                    >
                        Specialist
                    </label>
                    <select
                        id="agent-native-specialist"
                        v-model="specialist"
                        class="w-full rounded-md border border-border bg-background px-2.5 py-1.5 text-sm text-foreground"
                    >
                        <option
                            v-for="item in specialistOptions"
                            :key="item.key"
                            :value="item.key"
                        >
                            {{ item.label }}
                        </option>
                    </select>
                </div>

                <div class="space-y-1">
                    <label
                        class="text-xs font-medium text-muted-foreground"
                        for="agent-native-goal"
                    >
                        Goal
                    </label>
                    <textarea
                        id="agent-native-goal"
                        v-model="goal"
                        rows="3"
                        placeholder="What should we work on today?"
                        class="w-full resize-none rounded-md border border-border bg-background px-2.5 py-2 text-sm text-foreground"
                    />
                </div>

                <p v-if="statusMessage" class="text-xs text-muted-foreground">
                    {{ statusMessage }}
                </p>

                <div class="flex items-center justify-between gap-2">
                    <span class="text-[11px] text-muted-foreground">
                        Human approval required before publish
                    </span>
                    <button
                        type="submit"
                        :disabled="submitting || !goal.trim()"
                        class="rounded-md bg-primary px-3 py-1.5 text-xs font-medium text-primary-foreground disabled:opacity-50"
                    >
                        {{ submitting ? 'Starting...' : 'Run Agent' }}
                    </button>
                </div>
            </form>
        </section>

        <button
            v-if="!isOpen"
            type="button"
            class="rounded-full border border-border bg-card px-4 py-2 text-xs font-medium text-foreground shadow-md hover:bg-muted"
            @click="openPanel"
        >
            Specialists
        </button>
    </div>
</template>
