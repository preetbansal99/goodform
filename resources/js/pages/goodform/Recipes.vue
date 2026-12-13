<script setup lang="ts">
import { Head, Link } from '@inertiajs/vue3';
import { ref } from 'vue';

import { jsonHeaders } from '@/composables/useAgentNative';
import AppLayout from '@/layouts/AppLayout.vue';
import { recipe as create, run, toggle } from '@/routes/goodform/tools';
import { useAgentRunStore } from '@/stores/useAgentRunStore';

interface RecipeItem {
    id: string;
    name: string;
    natural_language_prompt: string;
    trigger_event: string;
    specialist: string;
    action_plan: string[];
    require_human_review: boolean;
    active: boolean;
    last_triggered_at: string | null;
}

const props = defineProps<{
    recipes: RecipeItem[];
    recentRuns: {
        id: string;
        status: string;
        goal: string;
        created_at: string;
    }[];
}>();

const items = ref<RecipeItem[]>([...props.recipes]);
const prompt = ref('');
const frequency = ref('manual');
const saving = ref(false);
const error = ref<string | null>(null);

const store = useAgentRunStore();
async function change(item: RecipeItem, execute: boolean) {
    saving.value = true;
    error.value = null;
    try {
        const response = await fetch(
            execute ? run.url(item.id) : toggle.url(item.id),
            {
                method: execute ? 'POST' : 'PATCH',
                headers: jsonHeaders(),
                body: JSON.stringify(execute ? {} : { active: !item.active }),
            },
        );
        const result = await response.json();
        if (!response.ok)
            throw new Error(result.message || 'Could not update recipe.');
        if (execute) {
            item.last_triggered_at = new Date().toISOString();
            await store.openDrawer(result.data.delegation.run.id);
        } else item.active = result.active;
    } catch (e) {
        error.value = e instanceof Error ? e.message : 'Try again.';
    } finally {
        saving.value = false;
    }
}
async function createRecipe(): Promise<void> {
    if (!prompt.value.trim()) {
        return;
    }
    saving.value = true;
    error.value = null;
    try {
        const res = await fetch(create.url(), {
            method: 'POST',
            headers: jsonHeaders(),
            body: JSON.stringify({
                prompt: prompt.value.trim(),
                frequency: frequency.value,
            }),
        });
        const json = await res.json();
        if (!res.ok) {
            throw new Error(json?.message ?? 'Could not compile recipe.');
        }
        items.value.unshift(json.data as RecipeItem);
        prompt.value = '';
        frequency.value = 'manual';
    } catch (err) {
        error.value = err instanceof Error ? err.message : 'Unexpected error.';
    } finally {
        saving.value = false;
    }
}
</script>

<template>
    <AppLayout full-width>
        <Head title="Agent Recipes" />
        <div
            class="mx-auto flex w-full max-w-5xl flex-col gap-6 px-4 py-8 md:px-8"
        >
            <header class="flex items-center justify-between gap-4">
                <div>
                    <h1
                        class="font-heading text-3xl font-semibold tracking-tight"
                    >
                        Agent recipes
                    </h1>
                    <p class="mt-1 text-sm text-muted-foreground">
                        Choose when to run a task. Scheduled tasks use your
                        ChatGPT plan while Goodform is running. You review each
                        result before creating a post.
                    </p>
                </div>
                <Link
                    href="/workspace/studio"
                    class="rounded-lg border px-3 py-1.5 text-xs font-medium hover:bg-muted"
                >
                    Back to Studio
                </Link>
            </header>

            <div class="rounded-xl border bg-card p-5">
                <label
                    class="text-xs font-semibold tracking-wide text-muted-foreground uppercase"
                >
                    What should the agent do?
                </label>
                <div class="mt-2 flex flex-wrap gap-2">
                    <select
                        aria-label="Run frequency"
                        v-model="frequency"
                        class="rounded border bg-background px-2 text-sm"
                    >
                        <option value="manual">Manual</option>
                        <option value="schedule_daily">Every 24 hours</option>
                        <option value="schedule_weekly">Every 7 days</option>
                    </select>
                    <input
                        v-model="prompt"
                        type="text"
                        placeholder="Write a draft based on our latest posts"
                        class="w-full rounded-lg border px-3 py-2 text-sm dark:bg-neutral-900"
                    />
                    <button
                        type="button"
                        :disabled="saving"
                        class="rounded-lg bg-foreground px-4 py-2 text-xs font-medium text-background disabled:opacity-50"
                        @click="createRecipe"
                    >
                        {{ saving ? 'Saving…' : 'Save recipe' }}
                    </button>
                </div>
                <p v-if="error" class="mt-2 text-xs text-red-600">
                    {{ error }}
                </p>
            </div>

            <div
                v-if="items.length === 0"
                class="rounded-xl border border-dashed p-10 text-center text-sm text-muted-foreground"
            >
                No agent recipes configured yet.
            </div>

            <div v-else class="grid gap-4 md:grid-cols-2">
                <div
                    v-for="recipe in items"
                    :key="recipe.id"
                    class="rounded-xl border bg-card p-4"
                >
                    <div class="flex items-center justify-between text-xs">
                        <span
                            class="rounded-full bg-muted px-2 py-0.5 font-medium"
                            >{{ recipe.trigger_event }}</span
                        >
                        <span class="font-medium text-emerald-600"
                            >Review required</span
                        >
                    </div>
                    <div class="mt-3 flex gap-4 text-sm">
                        <button
                            class="font-semibold underline"
                            :disabled="saving || !recipe.active"
                            @click="change(recipe, true)"
                        >
                            Run now</button
                        ><button
                            :disabled="saving"
                            @click="change(recipe, false)"
                        >
                            {{ recipe.active ? 'Pause' : 'Resume' }}
                        </button>
                    </div>
                    <p class="mt-2 text-xs text-muted-foreground">
                        {{
                            recipe.trigger_event === 'schedule_weekly'
                                ? 'Every seven days'
                                : recipe.trigger_event === 'schedule_daily'
                                  ? 'Every 24 hours'
                                  : 'Run manually or through the API.'
                        }}
                    </p>
                    <h2 class="mt-2 text-sm font-semibold">
                        {{ recipe.name }}
                    </h2>
                    <p class="mt-1 text-xs text-muted-foreground">
                        {{ recipe.natural_language_prompt }}
                    </p>
                    <p class="mt-3 text-[11px] text-muted-foreground">
                        <strong>{{
                            recipe.specialist.replaceAll('_', ' ')
                        }}</strong>
                        ·
                        {{
                            recipe.last_triggered_at
                                ? 'Last run ' +
                                  new Date(
                                      recipe.last_triggered_at,
                                  ).toLocaleString()
                                : 'No runs yet'
                        }}
                    </p>
                </div>
            </div>
            <section v-if="recentRuns.length">
                <h2 class="font-semibold">Recent runs</h2>
                <button
                    v-for="item in recentRuns"
                    :key="item.id"
                    class="block w-full truncate border-b py-3 text-left text-sm"
                    @click="store.openDrawer(item.id)"
                >
                    {{ item.status }} · {{ item.created_at }} · {{ item.goal }}
                </button>
            </section>
        </div>
    </AppLayout>
</template>
