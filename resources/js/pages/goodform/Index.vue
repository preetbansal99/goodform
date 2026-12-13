<script setup lang="ts">
import { Head, Link, usePage } from '@inertiajs/vue3';
import { IconArrowRight, IconLink } from '@tabler/icons-vue';
import { computed } from 'vue';

import { index as brain } from '@/actions/App/Http/Controllers/App/GoodformBrainController';
import { index as learning } from '@/actions/App/Http/Controllers/App/GoodformLearningController';
import { index as trends } from '@/actions/App/Http/Controllers/App/GoodformTrendController';
import InstagramOverview, {
    type InstagramOverview as InstagramOverviewData,
} from '@/components/goodform/InstagramOverview.vue';
import { useConnectChannelDialog } from '@/composables/useConnectChannelDialog';
import { openPostComposer } from '@/composables/useGlobalPostComposer';
import { getPlatformLabel } from '@/composables/usePlatformLogo';
import { useWorkspaceAbilities } from '@/composables/useWorkspaceAbilities';
import AppLayout from '@/layouts/AppLayout.vue';
import { formatNumberCompact } from '@/lib/utils';
import { insights } from '@/routes/app';
import { channels as channelSettings } from '@/routes/app/workspace';
import { index as draftChat } from '@/routes/goodform/chat';
import { useAgentRunStore } from '@/stores/useAgentRunStore';
import type { AnalyticsReport } from '@/types/analytics';
import type { SidebarChannel } from '@/types/channel';

defineProps<{
    today: {
        conversations: number;
        mentions: {
            id: string;
            title: string;
            platform: string;
            observed_at: string;
        }[];
        recipe: { id: string; goal: string; status: string } | null;
        pending: number;
        failed: number;
        drafts: number;
        localMedia: boolean;
        latest: string | null;
        learning: {
            title: string;
            status: string;
            metric: string;
            lift_percent: number | null;
            window_hours: number;
        }[];
    };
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
const agentStore = useAgentRunStore();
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
        <div
            class="mx-auto flex w-full max-w-6xl min-w-0 flex-col gap-5 px-4 py-8 md:px-8"
        >
            <header
                class="flex flex-wrap items-center justify-between gap-4 border-b pb-5"
            >
                <h1 class="font-heading text-3xl font-semibold tracking-tight">
                    {{ instagram?.label || 'Your workspace' }}
                </h1>
                <div class="flex flex-wrap items-center gap-5 text-sm">
                    <Link :href="draftChat.url()" class="hover:underline"
                        >Chat</Link
                    >
                    <Link :href="insights.url()" class="hover:underline"
                        >Insights</Link
                    >
                    <Link :href="channelSettings.url()" class="hover:underline"
                        >Channels ({{ connectedCount }})</Link
                    >
                    <button
                        v-if="connectedCount"
                        type="button"
                        class="rounded-lg bg-foreground px-4 py-2 font-medium text-background hover:opacity-85"
                        @click="
                            openPostComposer({
                                socialAccountIds: instagram
                                    ? [instagram.id]
                                    : [],
                            })
                        "
                    >
                        New post
                    </button>
                    <button
                        v-else-if="canManageAccounts"
                        type="button"
                        class="flex items-center gap-2 rounded-md bg-foreground px-4 py-2 text-background"
                        @click="openConnectDialog()"
                    >
                        <IconLink class="size-4" /> Connect a channel
                    </button>
                </div>
            </header>
            <section
                class="flex flex-wrap items-baseline gap-x-4 gap-y-2 text-sm tabular-nums"
            >
                <h2 class="font-medium">Today</h2>
                <Link
                    v-if="today.conversations"
                    href="/workspace/inbox"
                    class="underline"
                    >{{ today.conversations }} conversations in the last 24
                    hours</Link
                >
                <Link
                    href="/schedule"
                    class="text-muted-foreground hover:underline"
                    >{{ today.drafts }}
                    {{ today.drafts === 1 ? 'draft' : 'drafts' }} ·
                    {{ today.pending }} awaiting review<span
                        v-if="today.failed"
                        class="text-destructive"
                    >
                        · {{ today.failed }} failed</span
                    ></Link
                >
                <Link
                    v-if="today.latest"
                    :href="brain.url({ query: { run: today.latest } })"
                    class="font-medium underline"
                    >Resume latest ideas</Link
                >
                <details
                    v-if="today.localMedia && instagram"
                    class="text-muted-foreground"
                >
                    <summary class="cursor-pointer">
                        Publishing local media
                    </summary>
                    <p class="mt-2 max-w-xl">
                        This Mac stores files locally. Instagram needs a
                        publicly reachable media URL. Configure R2 or S3 before
                        publishing local uploads. You can still draft and
                        review.
                    </p>
                </details>
            </section>
            <Link
                v-if="today.mentions.length"
                :href="trends.url()"
                class="space-y-2 border-y py-3 text-sm"
                ><strong>Account mentions in fresh trends</strong>
                <p v-for="item in today.mentions" :key="item.id">
                    {{ item.platform }} · {{ item.title }}
                </p></Link
            >
            <button
                v-if="today.recipe"
                type="button"
                class="truncate border-b pb-3 text-left text-sm hover:underline"
                @click="agentStore.openDrawer(today.recipe.id)"
            >
                Latest recipe · {{ today.recipe.status }} ·
                {{ today.recipe.goal }}
            </button>
            <Link
                v-if="today.learning.length"
                :href="learning.url()"
                class="divide-y border-y"
                ><div
                    v-for="(item, i) in today.learning"
                    :key="i"
                    class="flex justify-between gap-3 py-3 text-sm"
                >
                    <span class="truncate">{{ item.title }}</span
                    ><span class="shrink-0"
                        >{{ item.window_hours }}h · {{ item.metric }} ·
                        {{
                            item.lift_percent === null
                                ? item.status.replaceAll('_', ' ')
                                : item.lift_percent + '%'
                        }}</span
                    >
                </div></Link
            >
            <InstagramOverview
                v-if="instagram"
                :key="instagram.id"
                :account="instagram"
            />
            <section v-else class="py-6">
                <h2 class="font-heading text-xl font-semibold">
                    {{
                        connectedCount
                            ? 'Your channels'
                            : 'Start with a social account'
                    }}
                </h2>
                <p v-if="!connectedCount" class="mt-2 text-muted-foreground">
                    Connect a channel to see past posts and start a draft.
                </p>
                <div
                    v-for="channel in channels"
                    :key="channel.id"
                    class="flex justify-between border-b py-3 text-sm"
                >
                    <span
                        >{{ channel.display_name }} ·
                        {{ channel.handle_label }}</span
                    ><span
                        >{{ getPlatformLabel(channel.platform) }} ·
                        {{ channel.status }}</span
                    >
                </div>
            </section>
            <nav
                aria-label="Workspace tools"
                class="flex flex-wrap gap-x-6 gap-y-3 border-y py-4 text-sm font-medium [&_a:hover]:underline"
            >
                <Link :href="brain.url()">Brain Studio</Link
                ><Link :href="trends.url()">Trend Desk</Link
                ><Link :href="learning.url()">Learning Journal</Link
                ><Link href="/workspace/studio">Studio</Link
                ><Link href="/workspace/inbox">Social Inbox</Link
                ><Link href="/workspace/recipes">Agent Recipes</Link>
            </nav>
            <Link
                :href="insights.url()"
                class="flex flex-wrap items-center gap-2 text-sm text-muted-foreground hover:underline"
            >
                {{ report.range.start }} – {{ report.range.end }} ·
                {{ metric(report.summary.posts.value) }}
                {{ report.summary.posts.value === 1 ? 'post' : 'posts' }} ·
                {{ metric(report.summary.views.value) }} views
                <span
                    v-if="
                        connectedCount &&
                        (!report.bounds.min ||
                            report.coverage.some(
                                (item) => item.status !== 'complete',
                            ))
                    "
                    >· Check data coverage</span
                ><IconArrowRight class="size-4" />
            </Link>
            <section
                v-if="highlights.length"
                class="rounded-xl border bg-card p-6"
            >
                <h2 class="text-lg font-semibold">Worth a closer look</h2>
                <p class="mt-1 text-sm text-muted-foreground">
                    Goodform scores from connected account history. Each score
                    compares views and engagement within the same platform,
                    format and observation hour, with at least three comparable
                    posts. The latest 300 publications are considered. Scores
                    describe past results; they do not predict future reach.
                </p>
                <div class="mt-4 divide-y">
                    <div
                        v-for="post in highlights"
                        :key="post.id"
                        class="flex items-center justify-between gap-4 py-3"
                    >
                        <div class="min-w-0">
                            <p class="truncate text-sm font-medium">
                                {{ post.excerpt || 'Untitled post' }}
                            </p>
                            <p class="text-xs text-muted-foreground">
                                {{ getPlatformLabel(post.platform) }} ·
                                {{ post.format }} ·
                                {{ metric(post.views) }} views ·
                                {{ post.cohort_size }} comparable
                            </p>
                        </div>
                        <span
                            class="shrink-0 text-base font-semibold tabular-nums"
                            >{{ post.score }} / 100</span
                        >
                    </div>
                </div>
            </section>
        </div>
    </AppLayout>
</template>
