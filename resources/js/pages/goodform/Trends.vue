<script setup lang="ts">
import { Head, router, usePoll } from '@inertiajs/vue3';
import { IconArrowUpRight, IconPencilPlus, IconPhoto, IconRefresh } from '@tabler/icons-vue';
import { computed, ref } from 'vue';

import { Button } from '@/components/ui/button';
import { jsonHeaders } from '@/composables/useAgentNative';
import { openPostComposer } from '@/composables/useGlobalPostComposer';
import date from '@/date';
import AppLayout from '@/layouts/AppLayout.vue';
import {
    visualToPngFile,
    type GeneratedVisualsResponse,
} from '@/lib/aiVisuals';
import { formatNumberCompact } from '@/lib/utils';
import { userTimezone } from '@/preferences';
import { refresh } from '@/routes/goodform/trends';

type SourceStatus =
    | 'included'
    | 'partial'
    | 'stale'
    | 'no_signals'
    | 'unavailable'
    | 'waiting'
    | 'not_configured'
    | 'unsupported';

type CollectionIssue = 'access_denied' | 'rate_limited' | 'unavailable';

interface PublicSignal {
    id: string;
    title: string;
    url: string;
    category: string;
    metrics: Record<string, number>;
    source_name?: string;
}

interface TrendSource {
    key: string;
    name: string;
    method: string | null;
    scope: string | null;
    status: SourceStatus;
    observed_at: string | null;
    issue: CollectionIssue | null;
    items: PublicSignal[];
}

const props = withDefaults(
    defineProps<{
        snapshot: {
            checked_at: string | null;
            fetched_at?: string | null;
            health_status?: 'fresh' | 'stale_fallback' | 'degraded';
            sources: TrendSource[];
        };
        matches?: PublicSignal[];
    }>(),
    {
        matches: () => [],
    },
);

const statuses: Record<SourceStatus, string> = {
    included: 'Included',
    partial: 'Partial data',
    stale: 'Last available',
    no_signals: 'No signals',
    unavailable: 'Unavailable',
    waiting: 'Awaiting collection',
    not_configured: 'Setup needed',
    unsupported: 'Not covered',
};

const issues: Record<CollectionIssue, string> = {
    access_denied: 'The provider denied access.',
    rate_limited: 'The provider has limited requests for now.',
    unavailable: 'The latest collection did not succeed.',
};

const sourceGroups = computed(() =>
    props.snapshot.sources.filter((source) => source.items.length > 0),
);
const hasEvidence = computed(() => sourceGroups.value.length > 0);
const isChecking = ref(false);
const draftingVisualId = ref<string | null>(null);
const draftError = ref('');

const formatInstant = (value: string): string =>
    date.formatDateTimeInTimezone(value, userTimezone.value);

const statusClass = (status: SourceStatus): string => {
    if (status === 'included') {
        return 'bg-primary-selected text-primary-text';
    }

    if (status === 'partial' || status === 'stale') {
        return 'bg-[#f8eee6] text-[#634534] dark:bg-[#302821] dark:text-[#f8eee6]';
    }

    return 'bg-muted text-muted-foreground';
};

const buildSignalDraft = (item: PublicSignal, sourceName?: string): string => {
    const label = sourceName ? `${sourceName} signal` : 'Trending signal';
    return `${item.title}\n\nAngle: What this ${label.toLowerCase()} means for our audience.\n\nSource: ${item.url}`;
};

const draftFromSignal = (item: PublicSignal, sourceName?: string): void => {
    openPostComposer({
        draft: {
            content: buildSignalDraft(item, sourceName),
            media: [],
            scheduled_at: null,
            label_ids: [],
        },
    });
};

const draftFromSignalWithVisuals = async (
    item: PublicSignal,
    sourceName?: string,
): Promise<void> => {
    if (draftingVisualId.value !== null) return;
    draftingVisualId.value = item.id;
    draftError.value = '';
    const content = buildSignalDraft(item, sourceName);
    try {
        const res = await fetch('/posts/ai/visuals', {
            method: 'POST',
            headers: jsonHeaders(),
            body: JSON.stringify({
                caption: content,
                prompt: item.title,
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
            data.images.map((visual, idx) => visualToPngFile(visual, idx)),
        );
        openPostComposer({
            draft: {
                content,
                media: [],
                scheduled_at: null,
                label_ids: [],
                files,
            },
        });
    } catch (err) {
        draftError.value =
            err instanceof Error ? err.message : 'Could not generate visuals right now.';
    } finally {
        draftingVisualId.value = null;
    }
};

usePoll(300_000, { only: ['snapshot', 'matches'] });

const checkForUpdates = (): void => {
    if (isChecking.value) {
        return;
    }

    router.post(
        refresh.url(),
        {},
        {
            only: ['snapshot', 'matches'],
            preserveScroll: true,
            onStart: () => {
                isChecking.value = true;
            },
            onFinish: () => {
                isChecking.value = false;
            },
        },
    );
};
</script>

<template>
    <AppLayout full-width>
        <Head title="Trend Desk" />
        <div
            class="mx-auto flex w-full max-w-6xl flex-col gap-8 px-4 py-8 md:px-8"
        >
            <header class="flex flex-wrap items-end justify-between gap-4">
                <div>
                    <h1
                        class="font-heading text-3xl font-semibold tracking-tight md:text-4xl"
                    >
                        Trend Desk
                    </h1>
                    <p class="mt-2 max-w-2xl text-sm text-muted-foreground">
                        A shared snapshot of public activity. Turn relevant
                        signals directly into drafts with matched visuals.
                    </p>
                </div>
                <div class="flex flex-wrap items-center gap-3">
                    <span
                        v-if="snapshot.health_status"
                        class="rounded-full bg-muted px-2.5 py-1 text-xs font-medium"
                    >
                        {{
                            snapshot.health_status === 'fresh'
                                ? 'Fresh'
                                : snapshot.health_status === 'stale_fallback'
                                  ? 'Stale fallback'
                                  : 'Degraded'
                        }}
                    </span>
                    <time
                        v-if="snapshot.checked_at"
                        :datetime="snapshot.checked_at"
                        class="text-xs text-muted-foreground"
                    >
                        Checked {{ formatInstant(snapshot.checked_at) }}
                    </time>
                    <Button
                        variant="outline"
                        type="button"
                        :loading="isChecking"
                        data-testid="trend-check-updates"
                        @click="checkForUpdates"
                    >
                        <IconRefresh class="size-4" />
                        Check for updates
                    </Button>
                </div>
            </header>

            <p v-if="draftError" class="text-sm text-destructive" role="alert">
                {{ draftError }}
            </p>

            <section
                v-if="matches.length > 0"
                class="rounded-xl border bg-card p-5"
                aria-label="Matched for your workspace"
            >
                <h2 class="text-base font-semibold">
                    Matched for your workspace
                </h2>
                <p class="mt-1 text-xs text-muted-foreground">
                    Signals matching your Brand Profile, connected channels, or
                    tracked competitors.
                </p>
                <div class="mt-3 grid gap-3 sm:grid-cols-2">
                    <div
                        v-for="item in matches"
                        :key="`match-${item.id}`"
                        class="flex flex-col justify-between gap-2 rounded-lg border p-3"
                    >
                        <div>
                            <a
                                :href="item.url"
                                target="_blank"
                                rel="noopener noreferrer"
                                class="text-sm font-medium hover:underline"
                            >
                                {{ item.title }}
                            </a>
                            <p class="mt-1 text-xs text-muted-foreground">
                                {{ item.source_name || item.category }}
                            </p>
                        </div>
                        <div class="flex flex-wrap gap-2">
                            <Button
                                type="button"
                                size="sm"
                                variant="outline"
                                @click="draftFromSignal(item, item.source_name)"
                            >
                                <IconPencilPlus class="me-1 size-3.5" />
                                Draft from signal
                            </Button>
                            <Button
                                type="button"
                                size="sm"
                                :disabled="draftingVisualId !== null"
                                :loading="draftingVisualId === item.id"
                                @click="draftFromSignalWithVisuals(item, item.source_name)"
                            >
                                <IconPhoto class="me-1 size-3.5" />
                                Draft + Visuals
                            </Button>
                        </div>
                    </div>
                </div>
            </section>

            <div class="grid gap-7 lg:grid-cols-[minmax(0,1fr)_20rem]">
                <section
                    class="min-w-0 space-y-5"
                    aria-labelledby="trend-evidence-title"
                >
                    <div>
                        <h2
                            id="trend-evidence-title"
                            class="text-lg font-semibold"
                        >
                            Public evidence
                        </h2>
                        <p class="mt-1 text-sm text-muted-foreground">
                            Counts describe the available snapshot. Follow a
                            source link to check the original.
                        </p>
                    </div>
                    <div
                        v-if="!hasEvidence"
                        class="rounded-xl border border-dashed p-7"
                        data-testid="trend-empty"
                    >
                        <h3 class="text-base font-semibold">
                            No public signals yet
                        </h3>
                        <p class="mt-2 max-w-md text-sm text-muted-foreground">
                            When an approved source returns its first usable
                            sample, it will appear here.
                        </p>
                    </div>
                    <article
                        v-for="source in sourceGroups"
                        :id="`trend-source-${source.key}`"
                        :key="source.key"
                        :data-testid="`trend-source-${source.key}`"
                        class="scroll-mt-6 rounded-xl border bg-card px-5 py-4"
                    >
                        <header
                            class="flex flex-wrap items-start justify-between gap-2 pb-3"
                        >
                            <div>
                                <h3 class="text-base font-semibold">
                                    {{ source.name }}
                                </h3>
                                <p
                                    v-if="source.observed_at"
                                    class="mt-1 text-xs text-muted-foreground"
                                >
                                    Observed
                                    {{ formatInstant(source.observed_at) }}
                                </p>
                            </div>
                            <span
                                class="rounded-full px-2 py-1 text-xs"
                                :class="statusClass(source.status)"
                            >
                                {{ statuses[source.status] }}
                            </span>
                        </header>
                        <ul class="divide-y divide-border">
                            <li
                                v-for="item in source.items"
                                :key="item.id"
                                class="py-3"
                            >
                                <div class="flex flex-wrap items-start justify-between gap-2">
                                    <div class="min-w-0 flex-1">
                                        <a
                                            :href="item.url"
                                            class="inline-flex items-start gap-1.5 text-sm font-medium break-words hover:underline"
                                            target="_blank"
                                            rel="noopener noreferrer"
                                        >
                                            {{ item.title }}
                                            <IconArrowUpRight
                                                aria-hidden="true"
                                                class="mt-0.5 size-3.5 shrink-0 text-muted-foreground"
                                            />
                                        </a>
                                        <p
                                            v-if="item.category"
                                            class="mt-1 text-xs text-muted-foreground"
                                        >
                                            {{ item.category }}
                                        </p>
                                        <dl
                                            class="mt-1 flex flex-wrap gap-x-4 gap-y-1 text-xs text-muted-foreground"
                                        >
                                            <div
                                                v-for="(value, metric) in item.metrics"
                                                :key="metric"
                                                class="flex flex-row-reverse items-center gap-1"
                                            >
                                                <dt>{{ metric }}</dt>
                                                <dd
                                                    class="font-medium text-foreground tabular-nums"
                                                >
                                                    {{ formatNumberCompact(value) }}
                                                </dd>
                                            </div>
                                        </dl>
                                    </div>
                                    <div class="flex shrink-0 items-center gap-1.5">
                                        <Button
                                            type="button"
                                            size="sm"
                                            variant="ghost"
                                            @click="draftFromSignal(item, source.name)"
                                        >
                                            <IconPencilPlus class="me-1 size-3.5" />
                                            Draft
                                        </Button>
                                        <Button
                                            type="button"
                                            size="sm"
                                            variant="outline"
                                            :disabled="draftingVisualId !== null"
                                            :loading="draftingVisualId === item.id"
                                            @click="draftFromSignalWithVisuals(item, source.name)"
                                        >
                                            <IconPhoto class="me-1 size-3.5" />
                                            + Visuals
                                        </Button>
                                    </div>
                                </div>
                            </li>
                        </ul>
                    </article>
                </section>

                <aside
                    class="self-start rounded-xl border bg-card px-5 py-4"
                    aria-labelledby="trend-coverage-title"
                >
                    <h2
                        id="trend-coverage-title"
                        class="text-base font-semibold"
                    >
                        Source coverage
                    </h2>
                    <ul class="mt-3 divide-y divide-border">
                        <li
                            v-for="source in snapshot.sources"
                            :key="source.key"
                            class="space-y-1.5 py-3"
                            :data-testid="`trend-coverage-${source.key}`"
                        >
                            <div
                                class="flex flex-wrap items-start justify-between gap-2"
                            >
                                <a
                                    v-if="source.items.length"
                                    :href="`#trend-source-${source.key}`"
                                    class="text-sm font-medium hover:underline"
                                    >{{ source.name }}</a
                                >
                                <span v-else class="text-sm font-medium">{{
                                    source.name
                                }}</span>
                                <span
                                    class="rounded-full px-2 py-0.5 text-xs"
                                    :class="statusClass(source.status)"
                                    >{{ statuses[source.status] }}</span
                                >
                            </div>
                            <p
                                v-if="source.scope"
                                class="text-xs text-muted-foreground"
                            >
                                {{ source.scope }}
                            </p>
                            <p
                                v-if="source.method"
                                class="text-xs leading-5 text-muted-foreground"
                            >
                                {{ source.method }}
                            </p>
                            <p
                                v-if="source.issue"
                                class="text-xs text-muted-foreground"
                            >
                                {{ issues[source.issue] }}
                            </p>
                        </li>
                    </ul>
                </aside>
            </div>
        </div>
    </AppLayout>
</template>
