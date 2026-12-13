<script setup lang="ts">
import { useForm } from '@inertiajs/vue3';
import { computed } from 'vue';

import { Button } from '@/components/ui/button';
import { Textarea } from '@/components/ui/textarea';
import { filled } from '@/lib/helpers';
import type {
    BrainCandidateId,
    BrainFeedback,
    BrainScore,
} from '@/types/goodform-brain';

import { feedback as saveFeedback } from '@/routes/goodform/brain';

const props = defineProps<{
    runId: string;
    candidateId: BrainCandidateId;
    saved?: BrainFeedback;
}>();

const dimensions: { key: BrainScore; label: string }[] = [
    { key: 'grounding', label: 'Evidence supports the claims' },
    { key: 'creator_fit', label: 'Fits your audience and constraints' },
    { key: 'originality', label: 'A distinct concept' },
    { key: 'execution_detail', label: 'Clear enough to produce' },
    { key: 'measurement', label: 'A meaningful, fair test' },
    { key: 'voice', label: 'Sounds like you' },
];

const emptyScores = (): Record<BrainScore, number> => ({
    grounding: 0,
    creator_fit: 0,
    originality: 0,
    execution_detail: 0,
    measurement: 0,
    voice: 0,
});

const form = useForm({
    candidate_id: props.candidateId,
    previous_id: props.saved?.id ?? null,
    scores: props.saved?.scores ?? emptyScores(),
    notes: props.saved?.notes ?? '',
    decision: props.saved?.decision ?? 'revise',
    reuse: props.saved?.reuse ?? false,
});

const title = computed(() => {
    if (filled(props.saved)) {
        return 'Edit quality review';
    }

    return 'Rate this direction';
});

const submit = (): void => {
    form.post(saveFeedback.url(props.runId), {
        preserveScroll: true,
        errorBag: 'brainFeedback',
    });
};
</script>

<template>
    <details class="border-t pt-3">
        <summary class="cursor-pointer text-sm font-medium">
            {{ title }}
        </summary>
        <form class="mt-4 space-y-3" @submit.prevent="submit">
            <p class="text-sm text-muted-foreground">
                Score each dimension from 1 (unusable) to 5 (ready with minor
                edits). Publish approval is a separate step.
            </p>
            <div class="grid gap-3 sm:grid-cols-2">
                <label
                    v-for="dimension in dimensions"
                    :key="dimension.key"
                    class="grid gap-1.5 text-xs font-medium"
                >
                    {{ dimension.label }}
                    <select
                        v-model.number="form.scores[dimension.key]"
                        required
                        class="h-9 w-full rounded-md border border-input bg-background px-2 text-sm"
                    >
                        <option :value="0" disabled>Choose a rating</option>
                        <option v-for="score in 5" :key="score" :value="score">
                            {{ score }}
                        </option>
                    </select>
                </label>
            </div>
            <label class="grid gap-1.5 text-sm font-medium">
                Verdict
                <select
                    v-model="form.decision"
                    class="h-9 rounded-md border border-input bg-background px-2 text-sm"
                >
                    <option value="keep">Keep</option>
                    <option value="revise">Revise</option>
                    <option value="reject">Reject</option>
                </select>
            </label>
            <label class="grid gap-1.5 text-sm font-medium">
                What worked, and what should change?
                <Textarea
                    v-model="form.notes"
                    minlength="10"
                    maxlength="2000"
                    required
                />
            </label>
            <label class="flex items-start gap-2 text-sm">
                <input v-model="form.reuse" type="checkbox" class="mt-1" />
                Include this feedback in future briefs for this creator and
                format.
            </label>
            <p v-if="saved" class="text-sm text-muted-foreground">
                Quality review saved.
            </p>
            <p
                v-for="error in form.errors"
                :key="error"
                class="text-sm text-destructive"
                role="alert"
            >
                {{ error }}
            </p>
            <Button
                type="submit"
                size="sm"
                variant="outline"
                :loading="form.processing"
                >Save quality review</Button
            >
        </form>
    </details>
</template>
