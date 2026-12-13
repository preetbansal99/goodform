<script setup lang="ts">
import { Link, useForm, usePage } from '@inertiajs/vue3';
import { computed, ref } from 'vue';

import { index as audience } from '@/actions/App/Http/Controllers/App/GoodformAudienceController';
import { index as brain } from '@/actions/App/Http/Controllers/App/GoodformBrainController';
import home from '@/actions/App/Http/Controllers/App/GoodformController';
import WritingAssistantPanel from '@/components/ai/WritingAssistantPanel.vue';
import InstagramSyncStatus from '@/components/goodform/InstagramSyncStatus.vue';
import { openPostComposer } from '@/composables/useGlobalPostComposer';
import { prepare } from '@/routes/goodform/brain';
import type { InstagramHistoryStatus } from '@/types/goodform-instagram-sync';

interface Publication {
    id: string;
    format: string;
    caption: string;
    published_at: string;
    observed_at: string | null;
    url: string | null;
    views: number | null;
    likes: number | null;
    saves: number | null;
    expires_at?: string;
}
export interface InstagramOverview {
    channels: { id: string; label: string }[];
    id: string;
    label: string;
    sync: InstagramHistoryStatus;
    followers: number | null;
    followers_date: string | null;
    feed_count: number;
    story_count: number;
    active_count: number;
    feed: Publication[];
    stories: Publication[];
    options: {
        reason: string;
        source: Publication;
        format_count: number;
        median_views: number | null;
    }[];
    experiment: {
        source: Publication;
        measured_count: number;
        format_count: number;
        median_views: number;
    } | null;
}
const props = defineProps<{ account: InstagramOverview }>();
const date = (value: string) =>
    new Date(value).toLocaleString(undefined, {
        dateStyle: 'medium',
        timeStyle: 'short',
    });
const page = usePage();
const plan = useForm({
    channel_id: props.account.id,
    source_id: props.account.options[0]?.source.id,
    format: 'carousel',
    niche: 'Use the connected account and its published topics',
    voice: 'Match the saved brand voice and recent posts',
    goal: 'Increase useful engagement with the existing audience',
    brief: 'Create three distinct follow-ups to the selected post. Use the available evidence and learning history. Each carousel outline item must be final slide copy of at most 180 characters. Avoid placeholders and unsupported claims.',
    include_brand_profile: true,
    include_trends: true,
    generate_now: true,
});
const stories = ref(false);
const choice = computed(
    () =>
        props.account.options.find((o) => o.source.id === plan.source_id) ??
        props.account.options[0],
);
const source = computed(() => choice.value?.source);
const comparison = computed(() => {
    const selected = choice.value;
    if (!selected) return [];
    const bars = [{ label: 'Views', value: selected.source.views }];
    if (selected.format_count > 1 && selected.median_views !== null) {
        bars.push({
            label: `Median · ${selected.format_count} posts in this format`,
            value: selected.median_views,
        });
    }
    return bars;
});
const guidance = computed(
    () =>
        (
            ({
                carousel:
                    'Open with a question, show a real example, then give readers a step to try.',
                story: 'Plan three frames with a visual and a short line of text for each.',
                image: 'Choose a single photograph that shows the answer to the opening question.',
                reel: 'Start with the payoff, then show how it happened in short vertical shots.',
            }) as Record<string, string>
        )[plan.format],
);
const brief = computed(() => {
    const post = source.value;
    if (!post) return '';
    return (
        'Write a short follow-up to this ' +
        post.format +
        '. Ask a question readers might have, then give them one useful step. Stick to the facts in this excerpt.\n\n' +
        post.caption
    );
});
const startDraft = (content: string) =>
    openPostComposer({
        socialAccountIds: [props.account.id],
        draft: { content, media: [], scheduled_at: null, label_ids: [] },
    });
const number = (n: number | null) => n?.toLocaleString() ?? '—';
</script>
<template>
    <section class="min-w-0 space-y-5">
        <div
            class="flex flex-wrap items-center justify-between gap-3 text-sm text-muted-foreground"
        >
            <div class="flex flex-wrap gap-x-4 gap-y-1 tabular-nums">
                <span class="font-medium text-foreground">Instagram</span
                ><span
                    v-if="account.followers !== null"
                    :title="account.followers_date ?? ''"
                    >{{ number(account.followers) }} followers</span
                ><span
                    >{{ account.feed_count }}
                    {{
                        account.feed_count === 1 ? 'feed post' : 'feed posts'
                    }}</span
                ><span
                    >{{ account.active_count }} active
                    {{ account.active_count === 1 ? 'Story' : 'Stories' }}</span
                >
            </div>
            <Link
                :href="audience.url({ query: { channel: account.id } })"
                class="hover:underline"
                >Audience &amp; highlights →</Link
            >
        </div>
        <div
            v-if="account.channels.length > 1"
            class="flex flex-wrap gap-4 text-sm"
        >
            <Link
                v-for="channel in account.channels"
                :key="channel.id"
                :href="home.url({ query: { channel: channel.id } })"
                :class="{ underline: account.id === channel.id }"
                >{{ channel.label }}</Link
            >
        </div>
        <div
            v-if="source && choice"
            class="grid overflow-hidden rounded-xl border bg-card lg:grid-cols-[minmax(0,1fr)_minmax(0,1.15fr)]"
        >
            <aside
                class="min-w-0 border-b bg-muted/40 p-5 md:p-6 lg:border-e lg:border-b-0"
            >
                <p class="text-sm font-medium text-muted-foreground">
                    {{ choice.reason }} · {{ source.format }}
                </p>
                <h2
                    class="mt-2 mb-3 font-heading text-2xl leading-tight font-medium text-balance wrap-anywhere"
                >
                    {{
                        source.caption.split('\n')[0].slice(0, 110) ||
                        'Your top post'
                    }}
                </h2>
                <p class="mb-5 text-sm text-muted-foreground">
                    {{ date(source.published_at)
                    }}<span v-if="source.saves !== null">
                        · {{ number(source.saves) }}
                        {{ source.saves === 1 ? 'save' : 'saves' }}</span
                    >
                </p>
                <div v-for="bar in comparison" :key="bar.label" class="mb-4">
                    <div class="mb-2 flex justify-between gap-2 text-sm">
                        <span>{{ bar.label }}</span
                        ><strong class="tabular-nums">{{
                            number(bar.value)
                        }}</strong>
                    </div>
                    <div
                        v-if="comparison.length > 1 && source.views !== null"
                        class="h-2 overflow-hidden rounded-sm bg-foreground/5"
                    >
                        <div
                            :style="{
                                width:
                                    (100 * (bar.value ?? 0)) /
                                        Math.max(
                                            1,
                                            source.views ?? 0,
                                            choice.median_views ?? 0,
                                        ) +
                                    '%',
                            }"
                            class="h-full"
                            :class="
                                bar.label === 'Views'
                                    ? 'bg-violet-600 dark:bg-primary'
                                    : 'bg-muted-foreground/60'
                            "
                        ></div>
                    </div>
                </div>
                <p class="text-xs leading-relaxed text-muted-foreground">
                    <template v-if="source.views === null"
                        >Instagram hasn’t supplied a view count for this
                        post.</template
                    >
                    <template v-else-if="comparison.length === 1"
                        >A comparison appears when another post in this format
                        has views.</template
                    >
                    <template v-else
                        >Lifetime views include more time for older
                        posts.</template
                    >
                </p>
                <Link
                    class="mt-5 inline-block text-sm font-medium underline underline-offset-4"
                    :href="
                        brain.url({
                            query: {
                                channel_id: account.id,
                                source_id: source.id,
                                intent: 'experiment',
                            },
                        })
                    "
                    >Prepare a brief from this post</Link
                >
            </aside>
            <div class="min-w-0 p-5 md:p-6">
                <h2
                    class="mb-2 font-heading text-2xl font-semibold tracking-tight"
                >
                    Plan a follow-up
                </h2>
                <p class="mb-5 text-sm leading-relaxed text-muted-foreground">
                    {{ guidance }}
                </p>
                <form
                    class="mb-5 space-y-3 border-b pb-5"
                    @submit.prevent="plan.post(prepare.url())"
                >
                    <label
                        v-if="account.options.length > 1"
                        class="block text-xs font-medium"
                        >Start from
                        <select
                            v-model="plan.source_id"
                            class="mt-1 w-full min-w-0 rounded border bg-background px-2 py-2 text-sm"
                            :disabled="plan.processing"
                        >
                            <option
                                v-for="o in account.options"
                                :key="o.source.id"
                                :value="o.source.id"
                            >
                                {{ o.reason }} ·
                                {{
                                    o.source.caption.slice(0, 54) ||
                                    date(o.source.published_at)
                                }}
                            </option>
                        </select></label
                    >
                    <div class="flex flex-wrap gap-2">
                        <select
                            aria-label="Format"
                            v-model="plan.format"
                            class="rounded border bg-background px-2 py-2 text-sm"
                        >
                            <option value="carousel">Carousel</option>
                            <option value="reel">Reel</option>
                            <option value="story">Story</option>
                            <option value="image">Image</option>
                        </select>
                        <button
                            type="submit"
                            class="rounded-lg bg-foreground px-4 py-2 text-sm font-medium text-background hover:opacity-85 disabled:opacity-60"
                            :disabled="plan.processing"
                        >
                            {{
                                plan.processing
                                    ? 'Building your brief…'
                                    : page.props.chatGptPermissions?.brain
                                      ? 'Generate three ideas'
                                      : 'Review three-idea brief'
                            }}
                        </button>
                    </div>
                    <details class="text-xs text-muted-foreground">
                        <summary class="cursor-pointer">
                            Uses brand, channel history, learning and fresh
                            trends
                        </summary>
                        <label class="mt-3 block"
                            >Goal<input
                                class="mt-1 block w-full rounded border bg-background p-2 text-foreground"
                                v-model="plan.goal"
                                required
                                maxlength="200" /></label
                        ><label class="mt-2 block"
                            >Brief<textarea
                                v-model="plan.brief"
                                rows="4"
                                maxlength="2500"
                                required
                                class="mt-1 w-full rounded border bg-background p-2 text-foreground"
                            />
                        </label>
                    </details>
                    <p
                        v-for="message in plan.errors"
                        :key="message"
                        class="text-sm text-destructive"
                        role="alert"
                    >
                        {{ message }}
                    </p>
                </form>
                <details>
                    <summary class="cursor-pointer text-sm font-medium">
                        Write a caption
                    </summary>
                    <div class="pt-3">
                        <WritingAssistantPanel
                            content=""
                            :key="source.id"
                            :initial-prompt="brief"
                            :channel="{
                                accountId: account.id,
                                platform: 'instagram',
                                label: 'Instagram',
                                contentType: 'instagram_feed',
                                limit: 2200,
                            }"
                            @insert="startDraft"
                        />
                    </div>
                </details>
            </div>
        </div>
        <p v-else class="border-l-2 pl-4 text-sm">
            Once a post has views, you can draft a follow-up here. Check sync
            details to see what’s available.
        </p>
        <div class="flex flex-wrap items-center justify-between gap-3">
            <div class="flex gap-5">
                <button
                    v-for="tab in [false, true]"
                    :key="String(tab)"
                    type="button"
                    :aria-pressed="stories === tab"
                    class="border-b-2 pb-1 font-medium"
                    :class="
                        stories === tab
                            ? 'border-current'
                            : 'border-transparent text-muted-foreground'
                    "
                    @click="stories = tab"
                >
                    {{ tab ? 'Stories' : 'Feed posts' }}
                </button>
            </div>
            <InstagramSyncStatus
                :channel-id="account.id"
                :sync="account.sync"
            />
        </div>
        <div class="divide-y border-t">
            <p
                v-if="!(stories ? account.stories : account.feed).length"
                class="py-5 text-sm text-muted-foreground"
            >
                No {{ stories ? 'Stories' : 'feed posts' }} collected yet.
            </p>
            <article
                v-for="item in stories ? account.stories : account.feed"
                :key="item.id"
                class="grid grid-cols-[1fr_auto] items-center gap-3 py-4 text-sm md:grid-cols-[minmax(0,1fr)_auto_auto] md:gap-6"
            >
                <div class="col-span-full min-w-0 md:col-span-1">
                    <p class="line-clamp-2 wrap-anywhere" :title="item.caption">
                        {{ item.caption || date(item.published_at) }}
                    </p>
                    <p class="mt-1 text-xs text-muted-foreground">
                        <span class="capitalize">{{ item.format }}</span> ·
                        {{
                            item.expires_at
                                ? (Date.parse(item.expires_at) > Date.now()
                                      ? 'Ends '
                                      : 'Ended ') + date(item.expires_at)
                                : date(item.published_at)
                        }}
                        <a
                            v-if="
                                item.url &&
                                (!item.expires_at ||
                                    Date.parse(item.expires_at) > Date.now())
                            "
                            :href="item.url"
                            target="_blank"
                            rel="noopener noreferrer"
                            class="ml-2 underline"
                            >Open on Instagram</a
                        >
                    </p>
                </div>
                <div
                    class="grid grid-cols-3 gap-3 tabular-nums md:gap-5 md:text-right"
                >
                    <div
                        v-for="(value, label) in {
                            Views: item.views,
                            Likes: item.likes,
                            Saves: item.saves,
                        }"
                        :key="label"
                        class="min-w-12 md:w-16"
                    >
                        {{ number(value)
                        }}<span class="block text-xs text-muted-foreground">{{
                            label
                        }}</span>
                    </div>
                </div>
                <Link
                    class="font-medium hover:underline"
                    :href="
                        brain.url({
                            query: {
                                channel_id: account.id,
                                source_id: item.id,
                                intent: 'experiment',
                            },
                        })
                    "
                    >Analyze →</Link
                >
            </article>
        </div>
    </section>
</template>
