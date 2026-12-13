<script setup lang="ts">
import { Head, Link, router } from '@inertiajs/vue3';
import { ref } from 'vue';

import BrandProfileExtractorCard from '@/components/goodform/BrandProfileExtractorCard.vue';
import CarouselBuilderCard from '@/components/goodform/CarouselBuilderCard.vue';
import InstagramGridPlanner, {
    type GridPostItem,
} from '@/components/goodform/InstagramGridPlanner.vue';
import PostingStreakBadge from '@/components/goodform/PostingStreakBadge.vue';
import { jsonHeaders } from '@/composables/useAgentNative';
import AppLayout from '@/layouts/AppLayout.vue';
import { competitor } from '@/routes/goodform/tools';

defineProps<{
    streak: {
        current_streak_days: number;
        longest_streak_days: number;
        posts_last_7_days: number;
        last_published_date: string | null;
    };
    instagramGrid: GridPostItem[];
    heatmap: {
        timezone: string;
        sample_size: number;
        top_slots: { day: string; hour: number; score: number }[];
    };
    competitors: {
        count: number;
        avg_engagement_rate: number;
        avg_posts_per_week: number;
        competitors: {
            id: string;
            platform: string;
            handle: string;
            engagement_rate: number;
            posts_per_week: number;
        }[];
    };
    oauthAtRisk: {
        id: string;
        platform: string;
        username: string | null;
        status: string;
        token_expires_at: string | null;
    }[];
}>();
const handle = ref('');
const rate = ref<number>();
const frequency = ref<number>();
const saving = ref(false);
const warning = ref('');
async function saveReference() {
    saving.value = true;
    warning.value = '';
    try {
        const response = await fetch(competitor.url(), {
            method: 'POST',
            headers: jsonHeaders(),
            body: JSON.stringify({
                platform: 'instagram',
                handle: handle.value,
                engagement_rate: rate.value,
                posts_per_week: frequency.value,
            }),
        });
        if (!response.ok) throw new Error((await response.json()).message);
        router.reload({ only: ['competitors'] });
        handle.value = '';
        rate.value = undefined;
        frequency.value = undefined;
    } catch (e) {
        warning.value = e instanceof Error ? e.message : 'Could not save.';
    } finally {
        saving.value = false;
    }
}
</script>

<template>
    <AppLayout full-width>
        <Head title="Goodform Studio" />
        <div
            class="mx-auto flex w-full max-w-6xl flex-col gap-6 px-4 py-8 md:px-8"
        >
            <header class="flex flex-wrap items-center justify-between gap-4">
                <div>
                    <h1
                        class="font-heading text-3xl font-semibold tracking-tight"
                    >
                        Creative studio
                    </h1>
                    <p class="mt-1 text-sm text-muted-foreground">
                        Build slides, check your feed and compare posting
                        patterns.
                    </p>
                </div>
                <div class="flex flex-wrap items-center gap-3">
                    <PostingStreakBadge
                        :current-streak-days="streak.current_streak_days"
                        :longest-streak-days="streak.longest_streak_days"
                        :posts-last-7-days="streak.posts_last_7_days"
                    />
                    <Link
                        href="/workspace/inbox"
                        class="text-sm font-medium hover:underline"
                    >
                        Social Inbox
                    </Link>
                    <Link
                        href="/workspace/recipes"
                        class="text-sm font-medium hover:underline"
                    >
                        Agent Recipes
                    </Link>
                </div>
            </header>

            <section
                v-if="oauthAtRisk.length > 0"
                class="rounded-xl border border-amber-300 bg-amber-50 p-4 text-sm text-amber-950 dark:border-amber-900 dark:bg-amber-950/40 dark:text-amber-200"
            >
                <p class="font-semibold">
                    OAuth Health Watchdog: {{ oauthAtRisk.length }} account(s)
                    disconnected or expiring within 72h
                </p>
                <ul class="mt-2 space-y-1 text-xs">
                    <li v-for="acc in oauthAtRisk" :key="acc.id">
                        {{ acc.platform }} (@{{ acc.username || 'account' }}) —
                        {{ acc.status }}
                    </li>
                </ul>
            </section>

            <section class="grid gap-6 lg:grid-cols-2">
                <BrandProfileExtractorCard />
                <CarouselBuilderCard />
            </section>

            <section class="grid gap-6 lg:grid-cols-2">
                <InstagramGridPlanner :posts="instagramGrid" />

                <div class="space-y-4">
                    <div class="rounded-xl border bg-card p-5">
                        <h2 class="text-sm font-semibold">Posting times</h2>
                        <p class="mt-1 text-xs text-muted-foreground">
                            {{ heatmap.sample_size }} published posts ·
                            {{ heatmap.timezone }}
                        </p>
                        <div class="mt-3 divide-y">
                            <div
                                v-for="slot in heatmap.top_slots"
                                :key="`${slot.day}-${slot.hour}`"
                                class="grid grid-cols-[7rem_1fr_auto] items-center gap-4 py-3 text-sm tabular-nums"
                            >
                                <p class="font-semibold">
                                    {{ slot.day }} ·
                                    {{ String(slot.hour).padStart(2, '0') }}:00
                                </p>
                                <div
                                    aria-hidden="true"
                                    class="h-2 overflow-hidden rounded-sm bg-muted"
                                >
                                    <div
                                        class="h-full bg-violet-600 dark:bg-primary"
                                        :style="{
                                            width:
                                                (100 * slot.score) /
                                                    Math.max(
                                                        1,
                                                        ...heatmap.top_slots.map(
                                                            (item) =>
                                                                item.score,
                                                        ),
                                                    ) +
                                                '%',
                                        }"
                                    ></div>
                                </div>
                                <p class="w-16 text-end text-muted-foreground">
                                    {{ slot.score }}
                                    {{ slot.score === 1 ? 'post' : 'posts' }}
                                </p>
                            </div>
                        </div>
                    </div>

                    <div class="rounded-xl border bg-card p-5">
                        <h2 class="text-sm font-semibold">
                            Competitor watchlist ({{ competitors.count }})
                        </h2>
                        <p class="mt-1 text-xs text-muted-foreground">
                            Average engagement
                            {{ competitors.avg_engagement_rate }}% ·
                            {{ competitors.avg_posts_per_week }} posts per week
                        </p>
                        <div
                            v-if="competitors.competitors.length === 0"
                            class="mt-3 text-xs text-muted-foreground"
                        >
                            Add an account below to compare your own
                            observations.
                        </div>
                        <ul v-else class="mt-3 divide-y text-xs">
                            <li
                                v-for="comp in competitors.competitors"
                                :key="comp.id"
                                class="flex items-center justify-between py-2"
                            >
                                <span class="font-medium"
                                    >{{ comp.platform }} / @{{
                                        comp.handle
                                    }}</span
                                >
                                <span class="text-muted-foreground"
                                    >{{ comp.engagement_rate }}% ER ·
                                    {{ comp.posts_per_week }}/wk</span
                                >
                            </li>
                        </ul>
                        <form
                            class="mt-4 grid gap-3 text-xs"
                            @submit.prevent="saveReference"
                        >
                            <p>
                                Enter an Instagram handle and your own figures.
                                Reuse a handle to update it. Today shows
                                mentions in Trend Desk titles.
                            </p>
                            <label
                                >Account
                                <input
                                    v-model.trim="handle"
                                    required
                                    pattern="@?[A-Za-z0-9_.]{1,30}"
                                    placeholder="@handle"
                                    class="block w-full rounded border bg-background p-2"
                            /></label>
                            <div class="grid grid-cols-2 gap-3">
                                <label
                                    >Engagement %<input
                                        v-model.number="rate"
                                        class="block w-full rounded border bg-background p-2"
                                        type="number"
                                        required
                                        min="0"
                                        max="100"
                                        step="any" /></label
                                ><label
                                    >Posts per week<input
                                        v-model.number="frequency"
                                        class="block w-full rounded border bg-background p-2"
                                        type="number"
                                        required
                                        min="0"
                                        max="100"
                                        step="any"
                                /></label>
                            </div>
                            <button
                                class="justify-self-start rounded bg-foreground px-3 py-2 text-background"
                                :disabled="saving"
                            >
                                Save benchmark
                            </button>
                            <p v-if="warning" role="alert">{{ warning }}</p>
                        </form>
                    </div>
                </div>
            </section>
        </div>
    </AppLayout>
</template>
