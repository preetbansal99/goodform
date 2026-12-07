<script setup lang="ts">
import { Head, Link, usePage } from '@inertiajs/vue3';
import {
    IconArrowRight,
    IconChartBar,
    IconCircleCheck,
    IconLink,
} from '@tabler/icons-vue';
import { computed } from 'vue';

import { index as brain } from '@/actions/App/Http/Controllers/App/GoodformBrainController';
import { index as learning } from '@/actions/App/Http/Controllers/App/GoodformLearningController';
import { index as trends } from '@/actions/App/Http/Controllers/App/GoodformTrendController';
import InstagramOverview, {type InstagramOverview as InstagramOverviewData} from '@/components/goodform/InstagramOverview.vue';
import AppLogo from '@/components/AppLogo.vue';
import { useConnectChannelDialog } from '@/composables/useConnectChannelDialog';
import { getPlatformLabel } from '@/composables/usePlatformLogo';
import { useWorkspaceAbilities } from '@/composables/useWorkspaceAbilities';
import AppLayout from '@/layouts/AppLayout.vue';
import { formatNumberCompact } from '@/lib/utils';
import { insights } from '@/routes/app';
import { channels as channelSettings } from '@/routes/app/workspace';
import type { AnalyticsReport } from '@/types/analytics';
import type { SidebarChannel } from '@/types/channel';

defineProps<{
    instagram: InstagramOverviewData | null;
    connectedCount: number;
    report: AnalyticsReport;
    highlights: {
        id: string;
        platform: string;
        format: string;
        excerpt: string | null;
        views: number;
        score: number;
        cohort_size: number;
    }[];
}>();

const page = usePage();
const channels = computed<SidebarChannel[]>(
    () => (page.props.channels as SidebarChannel[] | undefined) ?? [],
);
const { canManageAccounts } = useWorkspaceAbilities();
const { open: openConnectDialog } = useConnectChannelDialog();
const metric = (value: number | null): string =>
    value === null ? '—' : formatNumberCompact(value);
</script>

<template>
    <AppLayout full-width>
        <Head title="Goodform workspace" />
        <div class="mx-auto flex w-full max-w-6xl flex-col gap-6 px-4 py-8 md:px-8">
            <header class="flex flex-wrap items-end justify-between gap-4">
                <div>
                    <h1 class="font-heading text-3xl font-semibold tracking-tight md:text-4xl">
                        Goodform workspace
                    </h1>
                    <p class="mt-3 max-w-2xl text-sm text-muted-foreground">
                        Connect your channels to collect the history and metrics each network makes available.
                    </p>
                </div>
                <button
                    v-if="canManageAccounts"
                    type="button"
                    class="inline-flex items-center gap-2 rounded-lg bg-foreground px-4 py-2.5 text-sm font-medium text-background hover:opacity-85"
                    @click="openConnectDialog()"
                >
                    <IconLink class="size-4" /> Connect a channel
                </button>
            </header>

            <InstagramOverview v-if="instagram" :account="instagram" />

            <section class="grid gap-4 md:grid-cols-3" aria-label="Workspace overview">
                <div class="rounded-xl border bg-card p-5">
                    <p class="text-sm text-muted-foreground">Connected channels</p>
                    <p class="mt-2 text-3xl font-semibold tabular-nums">{{ connectedCount }}</p>
                    <p class="mt-1 text-xs text-muted-foreground">In this workspace</p>
                </div>
                <div class="rounded-xl border bg-card p-5">
                    <p class="text-sm text-muted-foreground">Posts in the available report</p>
                    <p class="mt-2 text-3xl font-semibold tabular-nums">{{ metric(report.summary.posts.value) }}</p>
                    <p class="mt-1 text-xs text-muted-foreground">{{ report.range.start }} through {{ report.range.end }}</p>
                </div>
                <div class="rounded-xl border bg-card p-5">
                    <p class="text-sm text-muted-foreground">Recorded views</p>
                    <p class="mt-2 text-3xl font-semibold tabular-nums">{{ metric(report.summary.views.value) }}</p>
                    <p class="mt-1 text-xs text-muted-foreground">Provider availability varies</p>
                </div>
            </section>

            <section class="grid gap-5 lg:grid-cols-[1.2fr_1fr]">
                <div class="rounded-xl border bg-card p-6">
                    <div class="mb-5 flex items-start justify-between gap-3">
                        <div>
                            <h2 class="text-lg font-semibold">Your connected accounts</h2>
                            <p class="mt-1 text-sm text-muted-foreground">
                                Accounts and sync status from the live workspace.
                            </p>
                        </div>
                        <IconLink class="size-5 text-[#bd7656]" />
                    </div>
                    <div v-if="channels.length" class="divide-y">
                        <div v-for="channel in channels" :key="channel.id" class="flex items-center justify-between gap-3 py-3">
                            <div class="min-w-0">
                                <p class="truncate text-sm font-medium">{{ channel.display_label }}</p>
                                <p class="text-xs text-muted-foreground">{{ getPlatformLabel(channel.platform) }} · {{ channel.handle_label }}</p>
                            </div>
                            <span class="shrink-0 rounded-full bg-muted px-2 py-1 text-xs capitalize">{{ channel.status ?? 'Unknown' }}</span>
                        </div>
                    </div>
                    <p v-else class="rounded-lg border border-dashed p-6 text-sm text-muted-foreground">
                        Connect a social account to begin collecting its available history.
                    </p>
                    <Link :href="channelSettings.url()" class="mt-5 inline-flex items-center gap-1 text-sm font-medium hover:underline">
                        Manage channels <IconArrowRight class="size-4" />
                    </Link>
                </div>

                <div class="rounded-xl border bg-[#f0ebfa] p-6 text-[#302849] dark:bg-[#242035] dark:text-[#f1eafe]">
                    <AppLogo variant="mark" class="mb-5 text-3xl" />
                    <h2 class="font-heading text-2xl font-semibold">Creator intelligence</h2>
                    <p class="mt-3 text-sm opacity-80">
                        Explore public trends, develop ideas from channel evidence, and measure approved posts.
                    </p>
                    <div class="mt-6 flex flex-wrap gap-3">
                        <Link :href="insights.url()" class="inline-flex items-center gap-2 rounded-lg bg-[#302849] px-4 py-2.5 text-sm font-medium text-white dark:bg-[#dfd2ff] dark:text-[#242035]">
                            <IconChartBar class="size-4" /> View insights
                        </Link>
                        <Link :href="brain.url()" class="inline-flex items-center gap-2 rounded-lg border border-current px-4 py-2.5 text-sm font-medium">
                            Brain Studio
                        </Link>
                        <Link :href="trends.url()" class="inline-flex items-center gap-2 rounded-lg border border-current px-4 py-2.5 text-sm font-medium">
                            Trend Desk
                        </Link>
                        <Link :href="learning.url()" class="inline-flex items-center gap-2 rounded-lg border border-current px-4 py-2.5 text-sm font-medium">
                            Learning Journal
                        </Link>
                    </div>
                </div>
            </section>

            <div v-if="connectedCount && !report.bounds.min" class="rounded-lg border border-dashed px-5 py-4 text-sm text-muted-foreground">
                Your accounts are connected, but analytics have not appeared yet. History collection may be running or the network may limit access. Check Insights for coverage and errors.
            </div>
            <div v-if="report.coverage.some((item) => item.status !== 'complete')" class="rounded-lg border border-dashed px-5 py-4 text-sm text-muted-foreground">
                Some analytics are still collecting or limited by provider access. Open Insights to see the status for each account.
            </div>

            <section v-if="highlights.length" class="rounded-xl border bg-card p-6">
                <h2 class="text-lg font-semibold">Worth a closer look</h2>
                <p class="mt-1 text-sm text-muted-foreground">
                    Goodform scores from connected account history. Each score compares views and engagement
                    within the same platform, format and observation hour, with at least three comparable posts.
                    The latest 300 publications are considered. Scores describe past results; they do not predict future reach.
                </p>
                <div class="mt-4 divide-y">
                    <div v-for="post in highlights" :key="post.id" class="flex items-center justify-between gap-4 py-3">
                        <div class="min-w-0">
                            <p class="truncate text-sm font-medium">{{ post.excerpt || 'Untitled post' }}</p>
                            <p class="text-xs text-muted-foreground">{{ getPlatformLabel(post.platform) }} · {{ post.format }} · {{ metric(post.views) }} views · {{ post.cohort_size }} comparable</p>
                        </div>
                        <span class="shrink-0 rounded-lg bg-[#f8eee6] px-3 py-2 text-sm font-semibold text-[#392b25]">{{ post.score }} / 100</span>
                    </div>
                </div>
            </section>

            <footer class="flex items-center gap-2 border-t pt-5 text-sm text-muted-foreground">
                <IconCircleCheck class="size-4" /> AI assists. You decide what to publish.
            </footer>
        </div>
    </AppLayout>
</template>
