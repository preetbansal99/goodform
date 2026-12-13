<script setup lang="ts">
import { Head, Link, useForm } from '@inertiajs/vue3';
import { computed } from 'vue';

import { store } from '@/actions/App/Http/Controllers/App/GoodformLearningController';
import { index as postsIndex } from '@/actions/App/Http/Controllers/App/PostController';
import InputError from '@/components/InputError.vue';
import { Button } from '@/components/ui/button';
import { Input } from '@/components/ui/input';
import { Textarea } from '@/components/ui/textarea';
import AppLayout from '@/layouts/AppLayout.vue';
import { goodform } from '@/routes/app';

type ApprovedPost = {
    id: string;
    revision: number;
    label: string;
    account: string;
    published: boolean;
};

type BaselineItem = {
    publication_id: string;
    title: string | null;
    observed_at: string;
    value: number;
};

type ExperimentStatus =
    | 'planned'
    | 'revision_changed'
    | 'insufficient'
    | 'awaiting'
    | 'above_target'
    | 'below_target';

type Experiment = {
    id: string;
    post_id: string;
    review_revision: number;
    title: string;
    factor: string;
    hypothesis: string;
    metric: string;
    window_hours: number;
    target_lift: number;
    retrospective: boolean;
    baseline_count: number;
    baseline_value: number | null;
    baseline: BaselineItem[];
    checkpoints: { hours: number; value: number | null }[];
    observed_value: number | null;
    observed_at: string | null;
    lift_percent: number | null;
    supporting_signals: {
        metric: string;
        observed: number;
        baseline: number;
        count: number;
    }[];
    status: ExperimentStatus;
};

const props = defineProps<{
    posts: ApprovedPost[];
    experiments: Experiment[];
    factors: string[];
    metrics: Record<string, string>;
    windows: number[];
}>();

const statusText: Record<ExperimentStatus, string> = {
    planned: 'Waiting for publication',
    revision_changed: 'The approved revision changed',
    insufficient: 'Insufficient baseline',
    awaiting: 'Waiting for a matching reading',
    above_target: 'Reached the target',
    below_target: 'Below the target',
};

const form = useForm({
    post_id: '',
    review_revision: 0,
    factor: '',
    hypothesis: '',
    metric: 'views',
    window_hours: 48,
    target_lift: 20,
});

const hasPosts = computed(() => props.posts.length > 0);
const hasExperiments = computed(() => props.experiments.length > 0);
const approvedPost = computed(() =>
    props.posts.find((post) => post.id === form.post_id),
);
const retrospective = computed(() => approvedPost.value?.published === true);
const approvalsHref = postsIndex.url({ query: { tab: 'approvals' } });

const needsBaseline = (experiment: Experiment): boolean =>
    experiment.status === 'insufficient';
const awaitsReading = (experiment: Experiment): boolean =>
    experiment.status === 'awaiting';

const submit = (): void => {
    const post = approvedPost.value;
    if (!post) {
        return;
    }

    form.review_revision = post.revision;
    form.post(store.url(), {
        preserveScroll: true,
        onSuccess: () => form.reset('post_id', 'review_revision', 'hypothesis'),
    });
};

const selectLabel = (post: ApprovedPost): string => {
    return `${post.label} · ${post.account}`;
};

const valueLabel = (value: number | null): string => {
    if (value === null) {
        return 'Unavailable';
    }

    return new Intl.NumberFormat(undefined, {
        maximumFractionDigits: 2,
    }).format(value);
};

const metricValue = (metric: string, value: number | null): string => {
    if (value === null || metric === 'views') {
        return valueLabel(value);
    }

    return `${valueLabel(value)}%`;
};

const hasResult = (experiment: Experiment): boolean => {
    return experiment.lift_percent !== null;
};

const hasBaseline = (experiment: Experiment): boolean => {
    return experiment.baseline_count > 0;
};

const hasSupportingSignals = (experiment: Experiment): boolean => {
    return experiment.supporting_signals.length > 0;
};

const baselineTitle = (observation: BaselineItem): string => {
    return observation.title ?? 'Post without a caption';
};

const observationDate = (instant: string | null): string => {
    if (instant === null) {
        return '';
    }

    return new Intl.DateTimeFormat(undefined, {
        dateStyle: 'medium',
        timeStyle: 'short',
    }).format(new Date(instant));
};
</script>

<template>
    <AppLayout full-width>
        <Head title="Learning Journal · Goodform" />
        <main class="mx-auto w-full max-w-6xl px-4 py-8 md:px-8">
            <Link
                :href="goodform.url()"
                class="text-sm text-muted-foreground hover:underline"
                >Goodform workspace</Link
            >
            <header class="mt-4 max-w-2xl">
                <h1 class="font-heading text-3xl font-semibold tracking-tight">
                    Learning Journal
                </h1>
                <p class="mt-3 text-sm leading-relaxed text-muted-foreground">
                    Choose one change to test on an approved post. Goodform
                    freezes comparable readings from the same channel and
                    format, then looks for a provider reading within one hour of
                    your chosen window.
                </p>
            </header>

            <div
                class="mt-8 grid items-start gap-6 lg:grid-cols-[minmax(0,1fr)_minmax(0,1.45fr)]"
            >
                <section
                    class="rounded-xl border bg-card p-5"
                    aria-labelledby="new-experiment-title"
                >
                    <h2
                        id="new-experiment-title"
                        class="font-heading text-xl font-semibold"
                    >
                        Plan an experiment
                    </h2>
                    <form
                        v-if="hasPosts"
                        class="mt-5 grid gap-4"
                        @submit.prevent="submit"
                    >
                        <label class="grid gap-2 text-sm font-medium">
                            Approved post
                            <select
                                v-model="form.post_id"
                                class="w-full rounded-md border bg-background px-3 py-2"
                                required
                            >
                                <option value="" disabled>
                                    Choose an approved post
                                </option>
                                <option
                                    v-for="post in posts"
                                    :key="post.id"
                                    :value="post.id"
                                >
                                    {{ selectLabel(post) }}
                                </option>
                            </select>
                            <InputError :message="form.errors.post_id" />
                            <InputError
                                :message="form.errors.review_revision"
                            />
                        </label>
                        <p
                            v-if="retrospective"
                            class="rounded-md bg-muted p-3 text-xs leading-relaxed text-muted-foreground"
                        >
                            This post is already published. Its result will be a
                            retrospective review and will stay out of Brain
                            Studio’s learning memory.
                        </p>
                        <label class="grid gap-2 text-sm font-medium">
                            Change to test
                            <select
                                v-model="form.factor"
                                class="w-full rounded-md border bg-background px-3 py-2"
                                required
                            >
                                <option value="" disabled>
                                    Choose one change
                                </option>
                                <option
                                    v-for="factor in factors"
                                    :key="factor"
                                    :value="factor"
                                >
                                    {{ factor }}
                                </option>
                            </select>
                            <InputError :message="form.errors.factor" />
                        </label>
                        <label class="grid gap-2 text-sm font-medium">
                            Hypothesis
                            <Textarea
                                v-model="form.hypothesis"
                                required
                                maxlength="1500"
                                placeholder="Opening with the result will increase views."
                                rows="3"
                            />
                            <InputError :message="form.errors.hypothesis" />
                        </label>
                        <label class="grid gap-2 text-sm font-medium">
                            Primary metric
                            <select
                                v-model="form.metric"
                                class="w-full rounded-md border bg-background px-3 py-2"
                                required
                            >
                                <option
                                    v-for="(label, metric) in metrics"
                                    :key="metric"
                                    :value="metric"
                                >
                                    {{ label }}
                                </option>
                            </select>
                            <InputError :message="form.errors.metric" />
                        </label>
                        <div class="grid grid-cols-2 gap-3">
                            <label class="grid gap-2 text-sm font-medium">
                                Observation window
                                <select
                                    v-model.number="form.window_hours"
                                    class="w-full rounded-md border bg-background px-3 py-2"
                                    required
                                >
                                    <option
                                        v-for="window in windows"
                                        :key="window"
                                        :value="window"
                                    >
                                        {{ window }} hours
                                    </option>
                                </select>
                                <InputError
                                    :message="form.errors.window_hours"
                                />
                            </label>
                            <label class="grid gap-2 text-sm font-medium">
                                Target lift (%)
                                <Input
                                    v-model="form.target_lift"
                                    type="number"
                                    min="5"
                                    max="100"
                                    step="0.1"
                                    required
                                />
                                <InputError
                                    :message="form.errors.target_lift"
                                />
                            </label>
                        </div>
                        <Button
                            type="submit"
                            class="justify-self-start"
                            :disabled="form.processing"
                            >Save experiment</Button
                        >
                    </form>
                    <div
                        v-else
                        class="mt-3 text-sm leading-relaxed text-muted-foreground"
                    >
                        <p>
                            Approve a post for a channel with insights to plan
                            its first experiment.
                        </p>
                        <Link
                            :href="approvalsHref"
                            class="mt-3 inline-block font-medium text-foreground underline"
                            >Open post approvals</Link
                        >
                    </div>
                </section>

                <section
                    class="flex flex-col gap-4"
                    aria-labelledby="experiments-title"
                >
                    <h2
                        id="experiments-title"
                        class="font-heading text-xl font-semibold"
                    >
                        Experiments
                    </h2>
                    <p
                        v-if="!hasExperiments"
                        class="rounded-xl border border-dashed p-5 text-sm text-muted-foreground"
                    >
                        Your saved experiments and measured results will appear
                        here.
                    </p>
                    <article
                        v-for="experiment in experiments"
                        :key="experiment.id"
                        class="rounded-xl border bg-card p-5"
                    >
                        <p class="text-sm font-medium text-muted-foreground">
                            {{ statusText[experiment.status] }}
                        </p>
                        <h3 class="mt-1 text-lg font-semibold">
                            {{ experiment.title }}
                        </h3>
                        <div
                            v-if="experiment.checkpoints.length"
                            class="my-3 flex flex-wrap gap-4 text-sm tabular-nums"
                        >
                            <span
                                v-for="point in experiment.checkpoints"
                                :key="point.hours"
                                >{{ point.hours }}h ·
                                {{
                                    point.value === null
                                        ? 'No reading'
                                        : metricValue(
                                              experiment.metric,
                                              point.value,
                                          )
                                }}</span
                            >
                        </div>
                        <p
                            v-if="experiment.retrospective"
                            class="mt-1 text-xs text-muted-foreground"
                        >
                            Retrospective review
                        </p>
                        <p class="mt-3 text-sm">{{ experiment.hypothesis }}</p>
                        <p class="mt-2 text-xs text-muted-foreground">
                            {{ experiment.factor }} ·
                            {{ metrics[experiment.metric] }} ·
                            {{ experiment.window_hours }} hours ·
                            {{ experiment.target_lift }}% target
                        </p>
                        <dl
                            class="mt-4 grid grid-cols-2 gap-3 rounded-lg bg-muted/50 p-3 text-sm sm:grid-cols-3"
                        >
                            <div>
                                <dt class="text-xs text-muted-foreground">
                                    Earlier posts
                                </dt>
                                <dd>{{ experiment.baseline_count }}</dd>
                            </div>
                            <div>
                                <dt class="text-xs text-muted-foreground">
                                    Baseline median
                                </dt>
                                <dd>
                                    {{
                                        metricValue(
                                            experiment.metric,
                                            experiment.baseline_value,
                                        )
                                    }}
                                </dd>
                            </div>
                            <div>
                                <dt class="text-xs text-muted-foreground">
                                    Measured value
                                </dt>
                                <dd>
                                    {{
                                        metricValue(
                                            experiment.metric,
                                            experiment.observed_value,
                                        )
                                    }}
                                </dd>
                            </div>
                        </dl>
                        <template v-if="hasResult(experiment)">
                            <p class="mt-3 text-sm font-medium">
                                {{ valueLabel(experiment.lift_percent) }}%
                                relative lift ·
                                {{ observationDate(experiment.observed_at) }}
                            </p>
                            <p
                                class="mt-2 text-xs leading-relaxed text-muted-foreground"
                            >
                                Timing, promotion, topic and audience changes
                                can also affect the result.
                            </p>
                        </template>
                        <p
                            v-if="needsBaseline(experiment)"
                            class="mt-3 text-xs text-muted-foreground"
                        >
                            Relative lift requires at least three earlier
                            comparable posts and a positive baseline median.
                        </p>
                        <p
                            v-if="awaitsReading(experiment)"
                            class="mt-3 text-xs text-muted-foreground"
                        >
                            Results depend on which metrics the provider returns
                            during the observation window.
                        </p>
                        <details
                            v-if="hasBaseline(experiment)"
                            class="mt-4 text-sm"
                        >
                            <summary class="cursor-pointer font-medium">
                                Baseline evidence
                            </summary>
                            <ul class="mt-3 grid gap-2">
                                <li
                                    v-for="observation in experiment.baseline"
                                    :key="observation.publication_id"
                                    class="flex items-baseline justify-between gap-4 border-b pb-2 text-xs"
                                >
                                    <span
                                        >{{ baselineTitle(observation) }} ·
                                        {{
                                            observationDate(
                                                observation.observed_at,
                                            )
                                        }}</span
                                    >
                                    <span class="shrink-0 tabular-nums">{{
                                        metricValue(
                                            experiment.metric,
                                            observation.value,
                                        )
                                    }}</span>
                                </li>
                            </ul>
                        </details>
                        <details
                            v-if="hasSupportingSignals(experiment)"
                            class="mt-4 text-sm"
                        >
                            <summary class="cursor-pointer font-medium">
                                Other measured signals
                            </summary>
                            <ul class="mt-3 grid gap-2 text-xs">
                                <li
                                    v-for="signal in experiment.supporting_signals"
                                    :key="signal.metric"
                                >
                                    {{ metrics[signal.metric] }} ·
                                    {{
                                        metricValue(
                                            signal.metric,
                                            signal.observed,
                                        )
                                    }}
                                    observed ·
                                    {{
                                        metricValue(
                                            signal.metric,
                                            signal.baseline,
                                        )
                                    }}
                                    median across {{ signal.count }} earlier
                                    posts
                                </li>
                            </ul>
                        </details>
                    </article>
                </section>
            </div>
        </main>
    </AppLayout>
</template>
