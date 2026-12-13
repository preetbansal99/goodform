<script setup lang="ts">
import { Head, Link, router, useForm } from '@inertiajs/vue3';
import { computed, watch } from 'vue';

import { Button } from '@/components/ui/button';
import { Input } from '@/components/ui/input';
import { Textarea } from '@/components/ui/textarea';
import date from '@/date';
import AppLayout from '@/layouts/AppLayout.vue';
import { userTimezone } from '@/preferences';
import { goodform } from '@/routes/app';
import { index, refresh } from '@/routes/goodform/audience';
import { destroy, store } from '@/routes/goodform/audience/references';

interface Segment {
    status: string;
    observed_at?: string;
    values?: { label: string; count: number }[];
}
interface Snapshot {
    checked_at?: string;
    retry_at?: string;
    next_check_at?: string;
    groups?: Record<string, Segment>;
}
type ReferenceKind = 'account' | 'highlight';
interface SourceNote {
    id: string;
    kind: ReferenceKind;
    label: string;
    note: string | null;
}
const props = defineProps<{
    channelId: string | null;
    channelOptions: { id: string; label: string }[];
    audience: {
        snapshot: Snapshot;
        followers: { date: string; count: number }[];
    } | null;
    references: SourceNote[];
    canEdit: boolean;
}>();
const refreshForm = useForm({ manual: false });
const referenceForm = useForm({
    kind: 'account' as ReferenceKind,
    label: '',
    note: '',
});
const inputClass = 'rounded-lg border bg-background px-3 py-2 text-sm';
const snapshot = computed(() => props.audience?.snapshot);
const latest = computed(() => props.audience?.followers[0]);
const previous = computed(() => props.audience?.followers[1]);
const refreshError = computed(() => Object.values(refreshForm.errors)[0]);
const statuses: Record<string, string> = {
    ineligible:
        'Meta withheld this breakdown because too few accounts qualify.',
    no_data: 'Meta returned no breakdown for this period.',
    permission: 'Instagram Insights permission is required.',
    authentication: 'Reconnect this Instagram account to read insights.',
    rate_limited: 'Meta has temporarily limited requests.',
    transient: 'Meta could not be reached. The latest check will retry.',
    malformed: 'Meta could not provide this breakdown for this account.',
};
const groups: Record<string, string> = { age: 'Age range', country: 'Country' };
function update(manual: boolean) {
    if (!props.channelId || refreshForm.processing) return;
    refreshForm.manual = manual;
    refreshForm.post(refresh.url(props.channelId), { preserveScroll: true });
}
watch(
    () => props.channelId,
    (id) => {
        referenceForm.reset();
        referenceForm.clearErrors();
        if (
            id &&
            (!snapshot.value?.next_check_at ||
                Date.parse(snapshot.value.next_check_at) <= Date.now())
        )
            update(false);
    },
    { immediate: true },
);
function saveReference() {
    if (!props.channelId) return;
    referenceForm.post(store.url(props.channelId), {
        preserveScroll: true,
        onSuccess: () => referenceForm.reset('label', 'note'),
    });
}
function selectChannel(event: Event) {
    router.get(
        index.url({
            query: { channel: (event.target as HTMLSelectElement).value },
        }),
    );
}
function removeReference(entry: SourceNote) {
    if (!props.channelId) return;
    router.delete(
        destroy.url({ channel: props.channelId, reference: entry.id }),
        { preserveScroll: true },
    );
}
function editReference(entry: SourceNote) {
    referenceForm.clearErrors();
    Object.assign(referenceForm, {
        kind: entry.kind,
        label: entry.label,
        note: entry.note ?? '',
    });
    document.getElementById('reference-label')?.focus();
}
</script>

<template>
    <AppLayout full-width>
        <Head title="Instagram audience" />
        <main
            class="mx-auto flex w-full max-w-6xl flex-col gap-6 px-4 py-8 md:px-8"
        >
            <header>
                <Link
                    :href="goodform.url()"
                    class="text-sm text-muted-foreground hover:underline"
                    >Goodform workspace</Link
                >
                <h1
                    class="mt-2 font-heading text-3xl font-semibold tracking-tight"
                >
                    Instagram audience
                </h1>
            </header>
            <p v-if="!channelId" class="rounded-xl border p-5">
                Connect an Instagram professional account to see its audience
                insights and add inspiration.
            </p>
            <template v-else>
                <div class="flex flex-wrap items-end justify-between gap-3">
                    <label class="grid gap-1 text-sm"
                        >Instagram account
                        <select
                            :value="channelId"
                            :class="inputClass"
                            @change="selectChannel"
                        >
                            <option
                                v-for="channel in channelOptions"
                                :key="channel.id"
                                :value="channel.id"
                            >
                                {{ channel.label }}
                            </option>
                        </select>
                    </label>
                    <Button
                        variant="outline"
                        :disabled="refreshForm.processing"
                        @click="update(true)"
                        >{{
                            refreshForm.processing
                                ? 'Checking…'
                                : 'Check audience'
                        }}</Button
                    >
                </div>
                <p
                    v-if="refreshError"
                    role="alert"
                    class="text-sm text-destructive"
                >
                    {{ refreshError }}
                </p>
                <section
                    class="border-y py-5"
                    aria-labelledby="followers-title"
                >
                    <h2
                        id="followers-title"
                        class="font-heading text-xl font-semibold"
                    >
                        Followers
                    </h2>
                    <template v-if="latest">
                        <p class="mt-2 text-3xl font-semibold tabular-nums">
                            {{ latest.count.toLocaleString() }}
                        </p>
                        <p class="text-sm text-muted-foreground">
                            Recorded {{ latest.date
                            }}<template v-if="previous">
                                ·
                                {{ latest.count - previous.count > 0 ? '+' : ''
                                }}{{
                                    (
                                        latest.count - previous.count
                                    ).toLocaleString()
                                }}
                                since {{ previous.date }}</template
                            >
                        </p>
                    </template>
                    <p v-else class="mt-2 text-sm text-muted-foreground">
                        Awaiting the first follower count from Instagram.
                    </p>
                </section>
                <section aria-labelledby="audience-breakdown">
                    <h2
                        id="audience-breakdown"
                        class="font-heading text-xl font-semibold"
                    >
                        Follower demographics
                    </h2>
                    <p class="mt-1 text-sm text-muted-foreground">
                        This month, up to 10 groups per breakdown. Instagram
                        reports eligible groups in aggregate. Individual
                        follower names and follow-back lists are unavailable.
                    </p>
                    <p
                        v-if="snapshot?.checked_at"
                        class="mt-1 text-xs text-muted-foreground"
                    >
                        Checked
                        {{
                            date.formatDateTimeInTimezone(
                                snapshot.checked_at,
                                userTimezone,
                            )
                        }}. Checks are limited to once every 15 minutes or
                        Meta’s retry interval.
                    </p>
                    <div class="mt-5 grid gap-8 md:grid-cols-2">
                        <article
                            v-for="(title, key) in groups"
                            :key="key"
                            class="min-w-0"
                        >
                            <h3 class="font-medium">{{ title }}</h3>
                            <p
                                v-if="
                                    snapshot?.groups?.[key]?.status !==
                                    'available'
                                "
                                class="mt-2 text-sm text-muted-foreground"
                            >
                                {{
                                    statuses[
                                        snapshot?.groups?.[key]?.status ?? ''
                                    ] ||
                                    (refreshForm.processing
                                        ? 'Checking Instagram…'
                                        : 'Awaiting an audience check.')
                                }}
                            </p>
                            <template
                                v-if="snapshot?.groups?.[key]?.observed_at"
                            >
                                <p class="mt-1 text-xs text-muted-foreground">
                                    Observed
                                    {{
                                        date.formatDateTimeInTimezone(
                                            snapshot.groups[key].observed_at!,
                                            userTimezone,
                                        )
                                    }}
                                </p>
                                <dl
                                    v-for="row in snapshot.groups[key].values"
                                    :key="row.label"
                                    class="mt-3 grid grid-cols-[minmax(4rem,1fr)_2fr_4rem] items-center gap-3 text-sm"
                                >
                                    <dt class="wrap-anywhere">
                                        {{ row.label }}
                                    </dt>
                                    <dd
                                        class="col-span-2 grid grid-cols-subgrid items-center text-end tabular-nums"
                                    >
                                        <span
                                            aria-hidden="true"
                                            class="h-2 overflow-hidden rounded-sm bg-muted"
                                        >
                                            <span
                                                class="block h-full bg-violet-600 dark:bg-primary"
                                                :style="{
                                                    width:
                                                        (100 * row.count) /
                                                            Math.max(
                                                                1,
                                                                ...(
                                                                    snapshot
                                                                        .groups[
                                                                        key
                                                                    ].values ??
                                                                    []
                                                                ).map(
                                                                    (group) =>
                                                                        group.count,
                                                                ),
                                                            ) +
                                                        '%',
                                                }"
                                            ></span>
                                        </span>
                                        {{ row.count.toLocaleString() }}
                                    </dd>
                                </dl>
                            </template>
                        </article>
                    </div>
                </section>
                <section
                    class="rounded-xl border bg-card p-5"
                    aria-labelledby="references-title"
                >
                    <h2
                        id="references-title"
                        class="font-heading text-xl font-semibold"
                    >
                        Inspiration and Highlights
                    </h2>
                    <p class="mt-1 text-sm text-muted-foreground">
                        Keep a private workspace watchlist or describe a saved
                        Story Highlight. Brain Studio can use the notes you
                        review. Instagram does not supply your Highlight
                        collections through this connection.
                    </p>
                    <div v-if="references.length" class="mt-4 divide-y">
                        <article
                            v-for="entry in references"
                            :key="entry.id"
                            class="flex items-start justify-between gap-3 py-3"
                        >
                            <div class="min-w-0">
                                <p class="font-medium">
                                    {{ entry.kind === 'account' ? '@' : ''
                                    }}{{ entry.label }}
                                </p>
                                <p class="text-xs text-muted-foreground">
                                    {{
                                        entry.kind === 'account'
                                            ? 'Watchlist account'
                                            : 'Highlight note'
                                    }}
                                </p>
                                <p
                                    v-if="entry.note"
                                    class="mt-1 text-sm break-words whitespace-pre-wrap"
                                >
                                    {{ entry.note }}
                                </p>
                            </div>
                            <div v-if="canEdit" class="flex gap-2 text-sm">
                                <button
                                    class="underline"
                                    type="button"
                                    @click="editReference(entry)"
                                >
                                    Use in form
                                </button>
                                <button
                                    class="underline"
                                    type="button"
                                    @click="removeReference(entry)"
                                >
                                    Remove
                                </button>
                            </div>
                        </article>
                    </div>
                    <form
                        v-if="canEdit"
                        class="mt-4 grid gap-3"
                        @submit.prevent="saveReference"
                    >
                        <label class="grid gap-1 text-sm"
                            >Reference type
                            <select
                                v-model="referenceForm.kind"
                                :class="inputClass"
                            >
                                <option value="account">
                                    Watchlist account
                                </option>
                                <option value="highlight">
                                    Saved Highlight
                                </option>
                            </select>
                        </label>
                        <label class="grid gap-1 text-sm" for="reference-label"
                            >{{
                                referenceForm.kind === 'account'
                                    ? 'Instagram handle'
                                    : 'Highlight name'
                            }}
                            <Input
                                id="reference-label"
                                v-model="referenceForm.label"
                                required
                                :maxlength="
                                    referenceForm.kind === 'account' ? 31 : 100
                                "
                            />
                        </label>
                        <p
                            v-if="referenceForm.errors.label"
                            role="alert"
                            class="text-sm text-destructive"
                        >
                            {{ referenceForm.errors.label }}
                        </p>
                        <label class="grid gap-1 text-sm"
                            >{{
                                referenceForm.kind === 'account'
                                    ? 'What you want to learn from this account (optional)'
                                    : 'What the Highlight contains and why it matters'
                            }}
                            <Textarea
                                v-model="referenceForm.note"
                                :required="referenceForm.kind === 'highlight'"
                                maxlength="1500"
                            />
                        </label>
                        <p
                            v-if="referenceForm.errors.note"
                            role="alert"
                            class="text-sm text-destructive"
                        >
                            {{ referenceForm.errors.note }}
                        </p>
                        <Button
                            class="justify-self-start"
                            type="submit"
                            :disabled="referenceForm.processing"
                            >Save reference</Button
                        >
                    </form>
                </section>
            </template>
        </main>
    </AppLayout>
</template>
