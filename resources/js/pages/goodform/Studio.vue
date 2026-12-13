<script setup lang="ts">
import { jsonHeaders } from '@/composables/useAgentNative';
import { competitor } from '@/routes/goodform/tools';
import { Head, Link, router } from '@inertiajs/vue3';
import { ref } from 'vue';

import BrandProfileExtractorCard from '@/components/goodform/BrandProfileExtractorCard.vue';
import CarouselBuilderCard from '@/components/goodform/CarouselBuilderCard.vue';
import InstagramGridPlanner, {
    type GridPostItem,
} from '@/components/goodform/InstagramGridPlanner.vue';
import PostingStreakBadge from '@/components/goodform/PostingStreakBadge.vue';
import AppLayout from '@/layouts/AppLayout.vue';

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
                        Goodform Studio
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
                        class="rounded-lg border px-3 py-1.5 text-xs font-medium hover:bg-muted"
                    >
                        Social Inbox
                    </Link>
                    <Link
                        href="/workspace/recipes"
                        class="rounded-lg border px-3 py-1.5 text-xs font-medium hover:bg-muted"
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
                        <h2 class="text-sm font-semibold">
                            Most frequent posting times ({{ heatmap.timezone }})
                        </h2>
                        <p class="mt-1 text-xs text-muted-foreground">
                            Based on {{ heatmap.sample_size }} published posts.
                            Frequency alone cannot predict reach.
                        </p>
                        <div class="mt-3 grid grid-cols-2 gap-2 sm:grid-cols-3">
                            <div
                                v-for="slot in heatmap.top_slots"
                                :key="`${slot.day}-${slot.hour}`"
                                class="rounded-lg border bg-muted/40 p-2.5 text-xs"
                            >
                                <p class="font-semibold">
                                    {{ slot.day }} ·
                                    {{ String(slot.hour).padStart(2, '0') }}:00
                                </p>
                                <p class="text-muted-foreground">
                                    {{ slot.score }} posts
                                </p>
                            </div>
                        </div>
                    </div>

                    <div class="rounded-xl border bg-card p-5">
                        <h2 class="text-sm font-semibold">
                            Competitor Watchlist ({{ competitors.count }})
                        </h2>
                        <p class="mt-1 text-xs text-muted-foreground">
                            Avg ER: {{ competitors.avg_engagement_rate }}% · Avg
                            cadence: {{ competitors.avg_posts_per_week }}/wk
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
                                Manual Instagram benchmarks. Enter the same
                                handle to update its figures. Today checks fresh
                                Trend Desk titles for these handles. This
                                doesn’t fetch private account data.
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
