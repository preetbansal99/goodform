<script setup lang="ts">
import { Head } from '@inertiajs/vue3';
import { ref } from 'vue';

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

const props = defineProps<{
    token: string;
    review: ReviewPayload | null;
    error: string | null;
}>();

const reviewerName = ref(props.review?.reviewer_name ?? '');
const feedback = ref('');
const submitting = ref(false);
const decisionResult = ref<string | null>(null);
const submitError = ref<string | null>(null);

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
        decisionResult.value = decision === 'approved'
            ? 'Approved! Your cryptographic sign-off has been recorded.'
            : 'Feedback sent. The post was returned to Draft for revision.';
    } catch (err) {
        submitError.value = err instanceof Error ? err.message : 'Unexpected error.';
    } finally {
        submitting.value = false;
    }
}
</script>

<template>
    <Head title="External Post Review" />
    <main class="mx-auto flex min-h-screen max-w-2xl flex-col justify-center px-4 py-12">
        <div class="rounded-2xl border bg-white p-6 shadow-sm dark:border-neutral-800 dark:bg-neutral-950">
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
