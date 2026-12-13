<script setup lang="ts">
import { Head } from '@inertiajs/vue3';
import { computed, reactive, ref } from 'vue';

interface ReviewPayload {
    post: {
        id: string;
        platform: string | null;
        content: string | null;
        scheduled_at: string | null;
        review_revision: number;
    };
    stage: {
        label: string;
        status: string;
    } | null;
    reviewer_name: string | null;
    bound_revision: number;
    bound_content_hash: string;
    is_stale: boolean;
    usable: boolean;
    expires_at: string;
}

interface BatchReviewItem {
    token: string;
    review: ReviewPayload | null;
    error: string | null;
}

const props = withDefaults(
    defineProps<{
        token: string;
        review: ReviewPayload | null;
        batch?: BatchReviewItem[] | null;
        batchTitle?: string | null;
        error: string | null;
    }>(),
    {
        batch: null,
        batchTitle: null,
    },
);

const isBatch = computed(() => Array.isArray(props.batch) && props.batch.length > 0);
const reviewerName = ref(props.review?.reviewer_name ?? '');
const feedback = ref('');
const submitting = ref(false);
const decisionResult = ref<string | null>(null);
const submitError = ref<string | null>(null);

const itemFeedback = reactive<Record<string, string>>({});
const itemDecision = reactive<Record<string, 'approved' | 'changes_requested'>>({});
const itemError = reactive<Record<string, string>>({});
const itemBusy = reactive<Record<string, boolean>>({});
const bulkApproving = ref(false);

const batchApprovedCount = computed(() => {
    if (!props.batch) return 0;
    return props.batch.filter((item) => itemDecision[item.token] === 'approved').length;
});

const remainingApprovable = computed(() => {
    if (!props.batch) return [];
    return props.batch.filter(
        (item) =>
            item.review?.usable &&
            !item.review.is_stale &&
            !itemDecision[item.token],
    );
});

async function submit(decision: 'approved' | 'changes_requested'): Promise<void> {
    submitting.value = true;
    submitError.value = null;
    try {
        const res = await fetch(`/api/v1/goodform/external-reviews/${props.token}/decide`, {
            method: 'POST',
            headers: { 'Content-Type': 'application/json', Accept: 'application/json' },
            body: JSON.stringify({
                decision,
                feedback: feedback.value.trim() || null,
                reviewer_name: reviewerName.value.trim() || null,
            }),
        });
        const json = await res.json();
        if (!res.ok) {
            throw new Error(json?.message ?? 'Could not record decision.');
        }
        decisionResult.value =
            decision === 'approved'
                ? 'Approved! Your cryptographic sign-off has been recorded.'
                : 'Feedback sent. The post was returned to Draft for revision.';
    } catch (err) {
        submitError.value = err instanceof Error ? err.message : 'Unexpected error.';
    } finally {
        submitting.value = false;
    }
}

async function submitBatchItem(
    itemToken: string,
    decision: 'approved' | 'changes_requested',
): Promise<void> {
    itemBusy[itemToken] = true;
    itemError[itemToken] = '';
    try {
        const res = await fetch(`/api/v1/goodform/external-reviews/${itemToken}/decide`, {
            method: 'POST',
            headers: { 'Content-Type': 'application/json', Accept: 'application/json' },
            body: JSON.stringify({
                decision,
                feedback: (itemFeedback[itemToken] ?? '').trim() || null,
                reviewer_name: reviewerName.value.trim() || null,
            }),
        });
        const json = await res.json();
        if (!res.ok) {
            throw new Error(json?.message ?? 'Could not record decision.');
        }
        itemDecision[itemToken] = decision;
    } catch (err) {
        itemError[itemToken] = err instanceof Error ? err.message : 'Unexpected error.';
    } finally {
        itemBusy[itemToken] = false;
    }
}

async function approveAllRemaining(): Promise<void> {
    if (bulkApproving.value || remainingApprovable.value.length === 0) return;
    bulkApproving.value = true;
    try {
        for (const item of remainingApprovable.value) {
            await submitBatchItem(item.token, 'approved');
        }
    } finally {
        bulkApproving.value = false;
    }
}
</script>

<template>
    <Head :title="isBatch ? (batchTitle || 'Batch Post Review') : 'External Post Review'" />
    <main class="mx-auto flex min-h-screen max-w-3xl flex-col justify-center px-4 py-12">
        <div
            v-if="isBatch && batch"
            class="space-y-6 rounded-2xl border bg-white p-6 shadow-sm dark:border-neutral-800 dark:bg-neutral-950"
        >
            <div class="flex flex-wrap items-center justify-between gap-3 border-b pb-4 dark:border-neutral-800">
                <div>
                    <h1 class="text-xl font-semibold">
                        {{ batchTitle || 'Goodform Batch Review' }}
                    </h1>
                    <p class="mt-1 text-xs text-neutral-500">
                        {{ batchApprovedCount }} of {{ batch.length }} approved
                    </p>
                </div>
                <button
                    v-if="remainingApprovable.length > 0"
                    type="button"
                    :disabled="bulkApproving"
                    class="rounded-lg bg-emerald-600 px-4 py-2 text-sm font-medium text-white disabled:opacity-50"
                    @click="approveAllRemaining"
                >
                    {{ bulkApproving ? 'Approving…' : `Approve all remaining (${remainingApprovable.length})` }}
                </button>
            </div>

            <input
                v-model="reviewerName"
                type="text"
                placeholder="Your name (optional, applied to all decisions)"
                class="w-full rounded-lg border px-3 py-2 text-sm dark:border-neutral-700 dark:bg-neutral-900"
            />

            <div class="space-y-4">
                <article
                    v-for="(item, idx) in batch"
                    :key="item.token"
                    class="rounded-xl border p-4 dark:border-neutral-800"
                >
                    <p v-if="item.error || !item.review" class="text-sm text-red-600">
                        Post #{{ idx + 1 }}: {{ item.error || 'Review link not found.' }}
                    </p>
                    <template v-else>
                        <div class="flex flex-wrap items-center justify-between gap-2 text-xs text-neutral-500">
                            <div class="flex items-center gap-2">
                                <span class="font-semibold text-neutral-900 dark:text-neutral-100">
                                    Post #{{ idx + 1 }}
                                </span>
                                <span class="rounded-full bg-neutral-100 px-2.5 py-0.5 font-medium uppercase dark:bg-neutral-800">
                                    {{ item.review.post.platform || 'social' }}
                                </span>
                                <span>Revision #{{ item.review.bound_revision }}</span>
                            </div>
                            <span
                                v-if="itemDecision[item.token]"
                                class="rounded-full px-2.5 py-0.5 font-medium"
                                :class="
                                    itemDecision[item.token] === 'approved'
                                        ? 'bg-emerald-100 text-emerald-800'
                                        : 'bg-amber-100 text-amber-800'
                                "
                            >
                                {{ itemDecision[item.token] === 'approved' ? 'Approved' : 'Changes requested' }}
                            </span>
                        </div>

                        <div class="mt-3 whitespace-pre-wrap rounded-lg bg-neutral-50 p-3.5 text-sm leading-relaxed dark:bg-neutral-900">
                            {{ item.review.post.content }}
                        </div>

                        <p v-if="item.review.is_stale" class="mt-3 rounded-lg bg-amber-50 p-2.5 text-xs text-amber-800">
                            This post was edited after this review link was issued.
                        </p>

                        <div v-else-if="item.review.usable && !itemDecision[item.token]" class="mt-3 space-y-2.5">
                            <textarea
                                v-model="itemFeedback[item.token]"
                                rows="2"
                                placeholder="Optional comment or requested edits"
                                class="w-full rounded-lg border px-3 py-2 text-sm dark:border-neutral-700 dark:bg-neutral-900"
                            />
                            <p v-if="itemError[item.token]" class="text-xs text-red-600">
                                {{ itemError[item.token] }}
                            </p>
                            <div class="flex gap-2">
                                <button
                                    type="button"
                                    :disabled="itemBusy[item.token] || bulkApproving"
                                    class="rounded-lg bg-emerald-600 px-3.5 py-1.5 text-xs font-medium text-white disabled:opacity-50"
                                    @click="submitBatchItem(item.token, 'approved')"
                                >
                                    Approve
                                </button>
                                <button
                                    type="button"
                                    :disabled="itemBusy[item.token] || bulkApproving"
                                    class="rounded-lg border border-neutral-300 px-3.5 py-1.5 text-xs font-medium disabled:opacity-50"
                                    @click="submitBatchItem(item.token, 'changes_requested')"
                                >
                                    Request Changes
                                </button>
                            </div>
                        </div>
                    </template>
                </article>
            </div>
        </div>

        <div v-else class="rounded-2xl border bg-white p-6 shadow-sm dark:border-neutral-800 dark:bg-neutral-950">
            <h1 class="text-xl font-semibold">Goodform Client Review</h1>

            <p v-if="error || !review" class="mt-4 rounded-lg bg-red-50 p-3 text-sm text-red-700">
                {{ error || 'Review link not found.' }}
            </p>

            <template v-else>
                <div class="mt-3 flex flex-wrap items-center gap-2 text-xs text-neutral-500">
                    <span class="rounded-full bg-neutral-100 px-2.5 py-0.5 font-medium uppercase dark:bg-neutral-800">
                        {{ review.post.platform || 'social' }}
                    </span>
                    <span>Revision #{{ review.bound_revision }}</span>
                    <span v-if="review.stage">Stage: {{ review.stage.label }}</span>
                </div>

                <div class="mt-4 whitespace-pre-wrap rounded-xl border bg-neutral-50 p-4 text-sm leading-relaxed dark:border-neutral-800 dark:bg-neutral-900">
                    {{ review.post.content }}
                </div>

                <p v-if="review.is_stale" class="mt-4 rounded-lg bg-amber-50 p-3 text-xs text-amber-800">
                    This post was edited after this review link was created. Request a fresh link before approving.
                </p>

                <p v-else-if="decisionResult" class="mt-4 rounded-lg bg-emerald-50 p-3 text-sm text-emerald-800">
                    {{ decisionResult }}
                </p>

                <div v-else-if="review.usable" class="mt-5 space-y-3">
                    <input
                        v-model="reviewerName"
                        type="text"
                        placeholder="Your name (optional)"
                        class="w-full rounded-lg border px-3 py-2 text-sm dark:border-neutral-700 dark:bg-neutral-900"
                    />
                    <textarea
                        v-model="feedback"
                        rows="3"
                        placeholder="Optional comment or requested edits"
                        class="w-full rounded-lg border px-3 py-2 text-sm dark:border-neutral-700 dark:bg-neutral-900"
                    />
                    <p v-if="submitError" class="text-xs text-red-600">{{ submitError }}</p>
                    <div class="flex gap-3">
                        <button
                            type="button"
                            :disabled="submitting"
                            class="rounded-lg bg-emerald-600 px-4 py-2 text-sm font-medium text-white disabled:opacity-50"
                            @click="submit('approved')"
                        >
                            Approve Exact Revision
                        </button>
                        <button
                            type="button"
                            :disabled="submitting"
                            class="rounded-lg border border-neutral-300 px-4 py-2 text-sm font-medium disabled:opacity-50"
                            @click="submit('changes_requested')"
                        >
                            Request Changes
                        </button>
                    </div>
                </div>
            </template>
        </div>
    </main>
</template>
