<script setup lang="ts">
import { index as audience } from '@/actions/App/Http/Controllers/App/GoodformAudienceController';
import { index as brain } from '@/actions/App/Http/Controllers/App/GoodformBrainController';
import home from '@/actions/App/Http/Controllers/App/GoodformController';
import InstagramSyncStatus from '@/components/goodform/InstagramSyncStatus.vue';
import type { InstagramHistoryStatus } from '@/types/goodform-instagram-sync';
import { Link } from '@inertiajs/vue3';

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
    experiment: {
        source: Publication;
        measured_count: number;
        format_count: number;
        median_views: number;
    } | null;
}
defineProps<{ account: InstagramOverview }>();
const date = (value: string) =>
    new Date(value).toLocaleString(undefined, {
        dateStyle: 'medium',
        timeStyle: 'short',
    });
</script>
<template>
    <section class="grid gap-5 rounded-xl border bg-card p-6">
        <div class="flex flex-wrap items-start justify-between gap-4">
            <div>
                <h2 class="text-2xl font-semibold">
                    Instagram · {{ account.label }}
                </h2>
                <p class="mt-1 text-sm text-muted-foreground">
                    {{ account.feed_count }} collected feed posts ·
                    {{ account.active_count }} active Stories<span
                        v-if="account.followers !== null"
                    >
                        · {{ account.followers.toLocaleString() }} followers on
                        {{ account.followers_date }}</span
                    >
                </p>
            </div>
            <InstagramSyncStatus
                :key="account.id"
                :channel-id="account.id"
                :sync="account.sync"
            />
        </div>
        <div v-if="account.channels.length > 1" class="flex flex-wrap gap-3">
            <Link
                v-for="channel in account.channels"
                :key="channel.id"
                class="underline"
                :href="home.url({ query: { channel: channel.id } })"
                >{{ channel.label }}</Link
            >
        </div>
        <section class="rounded-lg bg-muted p-4">
            <h3 class="font-semibold">What to try next</h3>
            <template v-if="account.experiment">
                <p class="mt-2">
                    Revisit the subject of your
                    {{ account.experiment.source.format }} from
                    {{ date(account.experiment.source.published_at) }}. Try
                    opening with an audience question. Keep the format the same
                    and record views after 24 hours.
                </p>
                <p
                    v-if="account.experiment.source.caption"
                    class="mt-2 text-sm"
                >
                    {{ account.experiment.source.caption }}
                </p>
                <p class="my-2 text-sm text-muted-foreground">
                    Source recorded
                    {{ account.experiment.source.views?.toLocaleString() }}
                    views, the highest among
                    {{ account.experiment.measured_count }} recently collected
                    feed posts with view counts.<span
                        v-if="account.experiment.format_count > 1"
                    >
                        Median across {{ account.experiment.format_count }} of
                        this format is
                        {{
                            account.experiment.median_views.toLocaleString()
                        }}.</span
                    >
                    These lifetime totals cover different lengths of time.
                </p>
                <Link
                    class="font-medium underline"
                    :href="
                        brain.url({
                            query: {
                                channel_id: account.id,
                                source_id: account.experiment.source.id,
                                intent: 'experiment',
                            },
                        })
                    "
                    >Prepare a brief from this post</Link
                >
            </template>
            <p v-else class="mt-1 text-sm">
                A post with recorded views will give you a starting point for
                your next experiment.
            </p>
        </section>
        <div class="grid gap-5 md:grid-cols-2">
            <section
                v-for="group in [
                    { label: 'Stories', items: account.stories },
                    { label: 'Feed posts', items: account.feed },
                ]"
                :key="group.label"
            >
                <h3 class="font-semibold">{{ group.label }}</h3>
                <p
                    v-if="!group.items.length"
                    class="mt-2 text-sm text-muted-foreground"
                >
                    No {{ group.label.toLowerCase() }} collected yet.
                </p>
                <article
                    v-for="item in group.items"
                    :key="item.id"
                    class="border-b py-3 text-sm"
                >
                    <strong class="capitalize">{{ item.format }}</strong> ·
                    {{ date(item.published_at) }}
                    <p v-if="item.caption" class="mt-1">{{ item.caption }}</p>
                    <p class="text-muted-foreground">
                        {{
                            item.views === null
                                ? 'Views unavailable'
                                : item.views.toLocaleString() + ' views'
                        }}<span v-if="item.likes !== null">
                            · {{ item.likes }} likes</span
                        ><span v-if="item.saves !== null">
                            · {{ item.saves }} saves</span
                        >
                    </p>
                    <p
                        v-if="item.expires_at"
                        class="text-xs text-muted-foreground"
                    >
                        Story window ends {{ date(item.expires_at) }}
                    </p>
                    <Link
                        class="mr-3 underline"
                        :href="
                            brain.url({
                                query: {
                                    channel_id: account.id,
                                    source_id: item.id,
                                    intent: 'experiment',
                                },
                            })
                        "
                        >Analyze this {{ item.format }}</Link
                    >
                    <a
                        v-if="
                            item.url &&
                            (!item.expires_at ||
                                Date.parse(item.expires_at) > Date.now())
                        "
                        :href="item.url"
                        target="_blank"
                        rel="noopener noreferrer"
                        class="underline"
                        >Open on Instagram</a
                    >
                </article>
            </section>
        </div>
        <Link
            class="text-sm font-medium underline"
            :href="audience.url({ query: { channel: account.id } })"
            >Audience, Highlights and inspiration accounts</Link
        >
    </section>
</template>
