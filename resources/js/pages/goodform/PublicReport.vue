<script setup lang="ts">
import { Head } from '@inertiajs/vue3';

defineProps<{
    report: {
        title: string;
        white_label: boolean;
        view_count: number;
        published_posts_count: number;
        heatmap: {
            timezone: string;
            top_slots: { day: string; hour: number; score: number }[];
        };
        competitors: {
            count: number;
            avg_engagement_rate: number;
            avg_posts_per_week: number;
        };
    } | null;
    error: string | null;
}>();
</script>

<template>
    <Head :title="report ? report.title : 'Live Report'" />
    <main class="mx-auto max-w-4xl px-4 py-12">
        <div v-if="error || !report" class="rounded-xl border p-8 text-center text-sm text-red-600">
            {{ error || 'Report unavailable.' }}
        </div>
        <div v-else class="space-y-6">
            <header>
                <p v-if="!report.white_label" class="text-xs font-semibold uppercase tracking-wider text-neutral-500">
                    Goodform Live Analytics Report
                </p>
                <h1 class="mt-1 text-3xl font-semibold">{{ report.title }}</h1>
            </header>

            <section class="grid gap-4 sm:grid-cols-3">
                <div class="rounded-xl border bg-white p-4 dark:border-neutral-800 dark:bg-neutral-950">
                    <p class="text-xs text-neutral-500">Published Posts</p>
                    <p class="mt-1 text-2xl font-semibold">{{ report.published_posts_count }}</p>
                </div>
                <div class="rounded-xl border bg-white p-4 dark:border-neutral-800 dark:bg-neutral-950">
                    <p class="text-xs text-neutral-500">Tracked Competitors</p>
                    <p class="mt-1 text-2xl font-semibold">{{ report.competitors.count }}</p>
                </div>
                <div class="rounded-xl border bg-white p-4 dark:border-neutral-800 dark:bg-neutral-950">
                    <p class="text-xs text-neutral-500">Report Views</p>
                    <p class="mt-1 text-2xl font-semibold">{{ report.view_count }}</p>
                </div>
            </section>

            <section class="rounded-xl border bg-white p-5 dark:border-neutral-800 dark:bg-neutral-950">
                <h2 class="text-sm font-semibold">Best-Time-to-Post Windows ({{ report.heatmap.timezone }})</h2>
                <div class="mt-3 grid gap-2 sm:grid-cols-5">
                    <div
                        v-for="slot in report.heatmap.top_slots"
                        :key="`${slot.day}-${slot.hour}`"
                        class="rounded-lg border p-2.5 text-xs"
                    >
                        <p class="font-semibold">{{ slot.day }} {{ String(slot.hour).padStart(2, '0') }}:00</p>
                        <p class="text-neutral-500">Score {{ slot.score }}</p>
                    </div>
                </div>
            </section>
        </div>
    </main>
</template>
