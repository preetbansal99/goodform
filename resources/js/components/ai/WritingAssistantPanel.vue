<script setup lang="ts">
import { useHttp, usePage } from '@inertiajs/vue3';
import {
    IconArrowLeft,
    IconCheck,
    IconLoader2,
    IconPhoto,
    IconRefresh,
    IconSparkles,
} from '@tabler/icons-vue';
import { trans } from 'laravel-vue-i18n';
import { computed, onBeforeUnmount, ref } from 'vue';

import CharacterCounter from '@/components/CharacterCounter.vue';
import { Button } from '@/components/ui/button';
import { Textarea } from '@/components/ui/textarea';
import {
    DESIGN_VIBES,
    VISUAL_SOURCE_LABEL,
    visualToPngFile,
    type DesignVibe,
    type GeneratedVisual,
    type GeneratedVisualsResponse,
} from '@/lib/aiVisuals';
import { extractErrorMessage } from '@/lib/httpError';
import {
    countPromptWords,
    PROMPT_MAX_LENGTH,
    PROMPT_MIN_WORDS,
} from '@/lib/promptWords';
import { formatNumber } from '@/lib/utils';
import { assist } from '@/routes/app/posts/ai';
import type { SharedData } from '@/types';

export type AssistantChannel = {
    accountId: string;
    platform: string;
    contentType: string | null;
    label: string;
    limit: number | null;
};

type RewriteMode =
    | 'rephrase'
    | 'shorten'
    | 'expand'
    | 'more_casual'
    | 'more_formal';

const REWRITE_MODES: RewriteMode[] = [
    'rephrase',
    'shorten',
    'expand',
    'more_casual',
    'more_formal',
];

const props = withDefaults(
    defineProps<{
        content: string;
        channel: AssistantChannel | null;
        initialPrompt?: string;
        allowVisuals?: boolean;
    }>(),
    {
        allowVisuals: false,
    },
);

const emit = defineEmits<{
    insert: [text: string];
    replace: [text: string];
    attach: [files: File[]];
}>();

const story = computed(() => props.channel?.contentType === 'instagram_story');
const promptId = props.initialPrompt
    ? 'follow-up-prompt'
    : 'writing-assistant-prompt';
const screen = ref<'actions' | 'prompt' | 'suggestion'>(
    props.initialPrompt || story.value ? 'prompt' : 'actions',
);
const prompt = ref(props.initialPrompt ?? '');
const copied = ref(false);
const lastPrompt = ref('');
const suggestion = ref('');
const suggestionAction = ref<'insert' | 'replace'>('insert');
const busy = ref(false);
const error = ref('');
const pendingMode = ref('generate');
const page = usePage<SharedData>();
const usesChatGpt = computed(
    () => page.props.chatGptPermissions?.writing === false,
);
const chatGptConsent = ref(false);
const canSubmitToProvider = computed(
    () => !usesChatGpt.value || chatGptConsent.value,
);

// Anti-slop ChatGPT visuals state (active only when allowVisuals is true)
const designVibe = ref<DesignVibe>(story.value ? 'frosted_story' : 'editorial');
const visualCount = ref<2 | 3 | 4>(3);
const alsoSourceVisuals = ref(true);
const visuals = ref<GeneratedVisual[]>([]);
const selectedVisualIds = ref<string[]>([]);
const visualsBusy = ref(false);
const attachingVisuals = ref(false);
const visualError = ref('');

type LintIssue = {
    severity: 'warn' | 'info';
    code: string;
    message: string;
    match?: string;
};
type LintResult = {
    score: number;
    issues: LintIssue[];
    summary: string;
    brand_profile_loaded: boolean;
};
const lintResult = ref<LintResult | null>(null);
const lintBusy = ref(false);
const showDiff = ref(false);

const selectedVisuals = computed(() =>
    visuals.value.filter((item) => selectedVisualIds.value.includes(item.id)),
);
const selectedVisualCount = computed(() => selectedVisuals.value.length);

const http = useHttp({
    mode: '',
    prompt: '',
    current_content: '',
    previous_content: '',
    platform: null as string | null,
    social_account_id: null as string | null,
    content_type: null as string | null,
    chatgpt_consent: false,
});

const visualsHttp = useHttp({
    prompt: '',
    caption: '',
    vibe: 'editorial' as DesignVibe,
    aspect_ratio: null as string | null,
    count: 3,
    platform: null as string | null,
    content_type: null as string | null,
    chatgpt_consent: false,
});

const lintHttp = useHttp({
    content: '',
    platform: null as string | null,
    limit: null as number | null,
});

onBeforeUnmount(() => {
    http.cancel();
    visualsHttp.cancel();
    lintHttp.cancel();
});

const spinnerLabel = computed(() =>
    REWRITE_MODES.includes(pendingMode.value as RewriteMode)
        ? trans(`posts.composer.assistant_modes.${pendingMode.value}`)
        : trans('posts.composer.assistant_generate'),
);

const hasContent = computed(() => props.content.trim().length > 0);
const promptWords = computed(() => countPromptWords(prompt.value));
const promptTooShort = computed(() => promptWords.value < PROMPT_MIN_WORDS);
const promptTooLong = computed(() => prompt.value.length > PROMPT_MAX_LENGTH);
const canGenerate = computed(
    () =>
        !busy.value &&
        canSubmitToProvider.value &&
        !promptTooShort.value &&
        !promptTooLong.value,
);

const defaultAspectRatio = computed(() => {
    if (story.value) return '9:16';
    if (props.channel?.platform?.includes('instagram')) return '4:5';
    return '4:5';
});

const toggleVisual = (id: string): void => {
    if (selectedVisualIds.value.includes(id)) {
        selectedVisualIds.value = selectedVisualIds.value.filter(
            (item) => item !== id,
        );
    } else {
        selectedVisualIds.value = [...selectedVisualIds.value, id];
    }
};

const generateVisuals = async (captionOverride?: string): Promise<void> => {
    if (!props.allowVisuals || visualsBusy.value || !canSubmitToProvider.value) {
        return;
    }

    const activeCaption = (
        captionOverride ??
        suggestion.value ??
        props.content ??
        ''
    ).trim();
    const activePrompt = (lastPrompt.value || prompt.value).trim();
    if (!activePrompt && !activeCaption) {
        return;
    }

    visualsBusy.value = true;
    visualError.value = '';

    visualsHttp.prompt = activePrompt;
    visualsHttp.caption = activeCaption;
    visualsHttp.vibe = designVibe.value;
    visualsHttp.aspect_ratio = defaultAspectRatio.value;
    visualsHttp.count = visualCount.value;
    visualsHttp.platform = props.channel?.platform ?? null;
    visualsHttp.content_type = props.channel?.contentType ?? null;
    visualsHttp.chatgpt_consent = usesChatGpt.value && chatGptConsent.value;

    try {
        const result = (await visualsHttp.post('/posts/ai/visuals')) as
            | GeneratedVisualsResponse
            | undefined;
        if (!result || !Array.isArray(result.images)) {
            visualError.value =
                Object.values(visualsHttp.errors)[0] ??
                'Could not generate visuals right now.';
            return;
        }
        visuals.value = result.images;
        selectedVisualIds.value = result.images.map((item) => item.id);
    } catch (exception) {
        visualError.value =
            extractErrorMessage(exception) ??
            'Could not generate visuals right now.';
    } finally {
        visualsBusy.value = false;
    }
};

const request = async (
    payload: {
        mode: string;
        prompt?: string;
        current_content?: string;
        previous_content?: string;
    },
    action: 'insert' | 'replace',
): Promise<void> => {
    if (busy.value || !canSubmitToProvider.value) return;
    busy.value = true;
    error.value = '';
    pendingMode.value = payload.mode;
    http.mode = payload.mode;
    http.prompt = payload.prompt ?? '';
    http.current_content = payload.current_content ?? '';
    http.previous_content = payload.previous_content ?? '';
    http.platform = props.channel?.platform ?? null;
    http.social_account_id = props.channel?.accountId ?? null;
    http.content_type = props.channel?.contentType ?? null;
    http.chatgpt_consent = usesChatGpt.value && chatGptConsent.value;
    try {
        const result = (await http.post(assist.url())) as
            | { content: string }
            | undefined;
        if (!result) {
            error.value =
                Object.values(http.errors)[0] ??
                trans('posts.composer.assistant_error');
            return;
        }
        copied.value = false;
        suggestion.value = result.content;
        suggestionAction.value = action;
        showDiff.value = false;
        screen.value = 'suggestion';

        void runLint(result.content);

        if (props.allowVisuals && alsoSourceVisuals.value) {
            void generateVisuals(result.content);
        }
    } catch (exception) {
        error.value =
            extractErrorMessage(exception) ??
            trans('posts.composer.assistant_error');
    } finally {
        busy.value = false;
    }
};

const runLint = async (text: string): Promise<void> => {
    const trimmed = text.trim();
    if (!trimmed) {
        lintResult.value = null;
        return;
    }
    lintBusy.value = true;
    lintHttp.content = trimmed;
    lintHttp.platform = props.channel?.platform ?? null;
    lintHttp.limit = props.channel?.limit ?? null;
    try {
        const res = (await lintHttp.post('/posts/ai/lint')) as
            | LintResult
            | undefined;
        if (res && typeof res.score === 'number') {
            lintResult.value = res;
        }
    } catch {
        // Non-blocking quality linter
    } finally {
        lintBusy.value = false;
    }
};

const openPrompt = (): void => {
    error.value = '';
    screen.value = 'prompt';
};

const generate = (): void => {
    if (!canGenerate.value) return;
    lastPrompt.value = prompt.value.trim();
    void request({ mode: 'generate', prompt: lastPrompt.value }, 'insert');
};

const regenerate = (): void => {
    void request(
        {
            mode: 'regenerate',
            prompt: lastPrompt.value,
            previous_content: suggestion.value,
        },
        'insert',
    );
};

const rewrite = (mode: RewriteMode): void => {
    void request({ mode, current_content: props.content }, 'replace');
};

const back = (): void => {
    error.value = '';
    visualError.value = '';
    screen.value = props.initialPrompt || story.value ? 'prompt' : 'actions';
};

const copyPlan = async () => {
    try {
        await navigator.clipboard.writeText(suggestion.value);
        copied.value = true;
    } catch {
        error.value = 'Select the frame plan and copy it manually.';
    }
};

const convertSelectedVisuals = async (): Promise<File[]> => {
    if (!props.allowVisuals || selectedVisuals.value.length === 0) {
        return [];
    }
    attachingVisuals.value = true;
    visualError.value = '';
    try {
        return await Promise.all(
            selectedVisuals.value.map((item, idx) =>
                visualToPngFile(item, idx),
            ),
        );
    } catch {
        visualError.value = 'Could not prepare selected images for attachment.';
        return [];
    } finally {
        attachingVisuals.value = false;
    }
};

const attachOnly = async (): Promise<void> => {
    if (attachingVisuals.value || selectedVisualCount.value === 0) return;
    const files = await convertSelectedVisuals();
    if (files.length > 0) {
        emit('attach', files);
    }
};

const accept = async (): Promise<void> => {
    if (attachingVisuals.value) return;

    if (props.allowVisuals && selectedVisualCount.value > 0) {
        const files = await convertSelectedVisuals();
        if (files.length === 0) {
            return;
        }
        emit('attach', files);
    }

    if (props.initialPrompt) {
        emit('insert', suggestion.value);
        return;
    }
    if (suggestionAction.value === 'insert') {
        emit('insert', suggestion.value);
    } else {
        emit('replace', suggestion.value);
    }
    suggestion.value = '';
    visuals.value = [];
    selectedVisualIds.value = [];
    screen.value = props.initialPrompt || story.value ? 'prompt' : 'actions';
};
</script>

<template>
    <div
        class="flex flex-col gap-4"
        :class="{ 'min-h-full': !initialPrompt }"
        data-testid="writing-assistant-panel"
    >
        <p v-if="story" class="text-sm text-muted-foreground">
            Plan three frames. Add the text to your photos or video before
            uploading. Instagram Stories don’t publish captions.
        </p>
        <label v-if="usesChatGpt" class="flex items-start gap-2 text-sm">
            <input
                v-model="chatGptConsent"
                type="checkbox"
                class="mt-1"
                :disabled="busy || visualsBusy"
            />
            <span>{{ $t('posts.composer.assistant_chatgpt_consent') }}</span>
        </label>
        <template v-if="screen === 'actions'">
            <p class="text-sm">
                {{ $t('posts.composer.assistant_question') }}
            </p>
            <div class="space-y-2">
                <Button
                    type="button"
                    variant="outline"
                    class="w-full justify-start"
                    data-testid="writing-assistant-mode-generate"
                    :disabled="busy"
                    @click="openPrompt"
                >
                    <IconSparkles class="size-4" />
                    {{ $t('posts.composer.assistant_modes.generate') }}
                </Button>
                <Button
                    v-for="mode in REWRITE_MODES"
                    :key="mode"
                    type="button"
                    variant="outline"
                    class="w-full justify-start"
                    :data-testid="`writing-assistant-mode-${mode}`"
                    :disabled="busy || !hasContent || !canSubmitToProvider"
                    @click="rewrite(mode)"
                >
                    {{ $t(`posts.composer.assistant_modes.${mode}`) }}
                </Button>
            </div>
            <IconLoader2
                v-if="busy"
                class="size-5 animate-spin"
                role="status"
                :aria-label="spinnerLabel"
            />
        </template>

        <template v-else-if="screen === 'prompt'">
            <Button
                type="button"
                v-if="!initialPrompt && !story"
                variant="ghost"
                size="icon"
                data-testid="writing-assistant-back"
                :aria-label="$t('posts.composer.assistant_back')"
                :disabled="busy"
                @click="back"
            >
                <IconArrowLeft class="size-4" />
            </Button>
            <div class="space-y-2">
                <label :for="promptId" class="block text-sm font-medium">
                    {{
                        initialPrompt
                            ? 'Edit the brief'
                            : story
                              ? 'What should the Story show?'
                              : $t('posts.composer.assistant_prompt_question')
                    }}
                </label>
                <Textarea
                    :id="promptId"
                    :disabled="busy"
                    :maxlength="PROMPT_MAX_LENGTH"
                    v-model="prompt"
                    data-testid="writing-assistant-prompt"
                    class="min-h-32 bg-background p-3 text-sm leading-relaxed"
                    :class="{ 'max-h-48': initialPrompt }"
                    :placeholder="
                        $t('posts.composer.assistant_prompt_placeholder')
                    "
                />
                <div
                    v-if="!initialPrompt"
                    class="flex items-start justify-between gap-3 text-xs text-muted-foreground"
                >
                    <p>{{ $t('posts.composer.assistant_tip') }}</p>
                    <CharacterCounter
                        class="shrink-0"
                        :exceeded="promptTooLong"
                        data-testid="writing-assistant-prompt-count"
                    >
                        {{
                            $t('posts.composer.assistant_prompt_count', {
                                count: formatNumber(prompt.length),
                                max: formatNumber(PROMPT_MAX_LENGTH),
                            })
                        }}
                    </CharacterCounter>
                </div>
                <p
                    v-if="promptTooShort"
                    class="text-xs text-muted-foreground"
                    data-testid="writing-assistant-prompt-hint"
                >
                    {{
                        $t('posts.composer.assistant_prompt_min_words', {
                            count: String(PROMPT_MIN_WORDS),
                        })
                    }}
                </p>
            </div>

            <div
                v-if="allowVisuals"
                class="space-y-2.5 rounded-lg border border-border/70 bg-background/60 p-3"
                data-testid="writing-assistant-visual-controls"
            >
                <div class="flex items-center justify-between gap-2">
                    <label
                        class="flex cursor-pointer items-center gap-2 text-xs font-medium text-foreground"
                    >
                        <input
                            v-model="alsoSourceVisuals"
                            type="checkbox"
                            class="rounded border-border"
                            :disabled="busy || visualsBusy"
                        />
                        Also source ChatGPT visuals
                    </label>
                    <div
                        class="inline-flex rounded-md border border-border bg-background p-0.5"
                    >
                        <button
                            v-for="n in [2, 3, 4] as const"
                            :key="n"
                            type="button"
                            class="rounded px-2 py-0.5 text-[11px] font-medium transition"
                            :class="
                                visualCount === n
                                    ? 'bg-primary text-primary-foreground'
                                    : 'text-muted-foreground hover:text-foreground'
                            "
                            :disabled="busy || visualsBusy"
                            @click="visualCount = n"
                        >
                            {{ n }}
                        </button>
                    </div>
                </div>

                <div class="flex flex-wrap gap-1.5">
                    <button
                        v-for="vibe in DESIGN_VIBES"
                        :key="vibe.value"
                        type="button"
                        class="rounded-md border px-2 py-1 text-xs font-medium transition"
                        :class="
                            designVibe === vibe.value
                                ? 'border-primary bg-primary text-primary-foreground'
                                : 'border-border bg-background text-muted-foreground hover:text-foreground'
                        "
                        :title="vibe.hint"
                        :disabled="busy || visualsBusy"
                        @click="designVibe = vibe.value"
                    >
                        {{ vibe.label }}
                    </button>
                </div>
            </div>

            <Button
                type="button"
                class="self-start"
                data-testid="writing-assistant-generate"
                :disabled="!canGenerate"
                @click="generate"
            >
                <IconLoader2 v-if="busy" class="size-4 animate-spin" />
                <IconSparkles v-else-if="!initialPrompt" class="size-4" />
                {{
                    initialPrompt
                        ? 'Draft caption'
                        : story
                          ? 'Plan frames'
                          : $t('posts.composer.assistant_generate')
                }}
            </Button>
        </template>

        <template v-else>
            <div class="space-y-3">
                <div class="flex items-center justify-between gap-2">
                    <h4 class="text-sm font-medium">
                        {{
                            story
                                ? 'Story frames'
                                : $t('posts.composer.assistant_suggestion')
                        }}
                    </h4>
                    <button
                        v-if="hasContent"
                        type="button"
                        class="text-xs font-medium text-primary hover:underline"
                        data-testid="writing-assistant-toggle-diff"
                        @click="showDiff = !showDiff"
                    >
                        {{ showDiff ? 'Hide diff' : 'Compare diff' }}
                    </button>
                </div>
                <div
                    v-if="showDiff && hasContent"
                    class="grid gap-2 rounded-md border bg-background p-3 text-xs"
                    data-testid="writing-assistant-diff"
                >
                    <div>
                        <span
                            class="mb-1 block font-semibold text-muted-foreground"
                        >
                            Original
                        </span>
                        <p
                            class="rounded bg-destructive/10 p-2 whitespace-pre-wrap text-foreground/80 line-through"
                        >
                            {{ content }}
                        </p>
                    </div>
                    <div>
                        <span
                            class="mb-1 block font-semibold text-emerald-700 dark:text-emerald-400"
                        >
                            Suggested
                        </span>
                        <p
                            class="rounded bg-emerald-500/10 p-2 whitespace-pre-wrap text-foreground"
                        >
                            {{ suggestion }}
                        </p>
                    </div>
                </div>
                <p
                    v-else
                    class="rounded-md border bg-background p-3 text-sm whitespace-pre-wrap"
                    data-testid="writing-assistant-suggestion"
                >
                    {{ suggestion }}
                </p>

                <div
                    v-if="lintBusy || lintResult"
                    class="space-y-2 rounded-lg border border-border/70 bg-background/60 p-3 text-xs"
                    data-testid="writing-assistant-linter"
                >
                    <div class="flex items-center justify-between gap-2">
                        <span class="font-medium text-foreground">
                            Voice &amp; evidence check
                        </span>
                        <span
                            v-if="lintBusy"
                            class="text-muted-foreground"
                        >
                            Checking…
                        </span>
                        <span
                            v-else-if="lintResult"
                            class="rounded-full px-2 py-0.5 text-[11px] font-semibold"
                            :class="
                                lintResult.score >= 85
                                    ? 'bg-emerald-500/15 text-emerald-700 dark:text-emerald-300'
                                    : lintResult.score >= 65
                                      ? 'bg-amber-500/15 text-amber-700 dark:text-amber-300'
                                      : 'bg-destructive/15 text-destructive'
                            "
                        >
                            Score {{ lintResult.score }}/100
                        </span>
                    </div>
                    <p v-if="lintResult" class="text-muted-foreground">
                        {{ lintResult.summary }}
                    </p>
                    <ul
                        v-if="lintResult && lintResult.issues.length > 0"
                        class="space-y-1"
                    >
                        <li
                            v-for="(issue, idx) in lintResult.issues"
                            :key="idx"
                            class="flex items-start gap-1.5"
                        >
                            <span
                                class="mt-0.5 shrink-0 rounded px-1 py-0.2 text-[10px] font-semibold uppercase"
                                :class="
                                    issue.severity === 'warn'
                                        ? 'bg-amber-500/20 text-amber-700 dark:text-amber-300'
                                        : 'bg-muted text-muted-foreground'
                                "
                            >
                                {{ issue.severity }}
                            </span>
                            <span class="text-foreground/90">
                                {{ issue.message }}
                            </span>
                        </li>
                    </ul>
                </div>
            </div>

            <div
                v-if="allowVisuals"
                class="space-y-2.5 rounded-lg border border-border/70 bg-background/60 p-3"
                data-testid="writing-assistant-visuals"
            >
                <div class="flex flex-wrap items-center justify-between gap-2">
                    <div class="flex items-center gap-1.5 text-xs font-medium">
                        <IconPhoto class="size-3.5 text-muted-foreground" />
                        <span>Design visuals</span>
                        <span
                            v-if="visuals.length"
                            class="text-muted-foreground"
                        >
                            ({{ selectedVisualCount }}/{{ visuals.length }})
                        </span>
                    </div>
                    <Button
                        type="button"
                        variant="ghost"
                        size="sm"
                        class="h-7 px-2 text-xs"
                        :disabled="visualsBusy || !canSubmitToProvider"
                        @click="generateVisuals(suggestion)"
                    >
                        <IconLoader2
                            v-if="visualsBusy"
                            class="size-3.5 animate-spin"
                        />
                        <IconRefresh v-else class="size-3.5" />
                        {{ visuals.length ? 'Regenerate' : 'Generate visuals' }}
                    </Button>
                </div>

                <div class="flex flex-wrap gap-1">
                    <button
                        v-for="vibe in DESIGN_VIBES"
                        :key="vibe.value"
                        type="button"
                        class="rounded border px-2 py-0.5 text-[11px] font-medium transition"
                        :class="
                            designVibe === vibe.value
                                ? 'border-primary bg-primary text-primary-foreground'
                                : 'border-border bg-background text-muted-foreground hover:text-foreground'
                        "
                        :disabled="visualsBusy"
                        @click="designVibe = vibe.value"
                    >
                        {{ vibe.label }}
                    </button>
                </div>

                <p
                    v-if="visualError"
                    class="rounded bg-destructive/10 px-2.5 py-1.5 text-xs text-destructive"
                >
                    {{ visualError }}
                </p>

                <div
                    v-if="visualsBusy && visuals.length === 0"
                    class="grid grid-cols-2 gap-2"
                >
                    <div
                        v-for="n in visualCount"
                        :key="n"
                        class="aspect-[4/5] animate-pulse rounded-md border border-border bg-muted"
                    />
                </div>

                <div
                    v-else-if="visuals.length > 0"
                    class="grid grid-cols-2 gap-2"
                >
                    <button
                        v-for="item in visuals"
                        :key="item.id"
                        type="button"
                        class="group relative overflow-hidden rounded-md border text-left transition"
                        :class="
                            selectedVisualIds.includes(item.id)
                                ? 'border-primary ring-2 ring-primary/30'
                                : 'border-border opacity-65 hover:opacity-100'
                        "
                        @click="toggleVisual(item.id)"
                    >
                        <img
                            :src="item.image_data_uri"
                            :alt="item.title"
                            class="aspect-[4/5] w-full bg-muted object-cover"
                        />
                        <span
                            class="absolute top-1.5 left-1.5 flex size-5 items-center justify-center rounded-full shadow-sm"
                            :class="
                                selectedVisualIds.includes(item.id)
                                    ? 'bg-primary text-primary-foreground'
                                    : 'bg-background/90 text-muted-foreground'
                            "
                        >
                            <IconCheck
                                v-if="selectedVisualIds.includes(item.id)"
                                class="size-3.5"
                            />
                        </span>
                        <span
                            class="absolute top-1.5 right-1.5 rounded-full bg-background/90 px-1.5 py-0.5 text-[10px] font-medium text-foreground shadow-sm"
                        >
                            {{ VISUAL_SOURCE_LABEL[item.image_source] }}
                        </span>
                        <div
                            class="truncate border-t border-border/60 bg-background/95 px-2 py-1 text-[11px] font-medium text-foreground"
                        >
                            {{ item.title }}
                        </div>
                    </button>
                </div>
            </div>

            <div class="flex flex-wrap items-center justify-end gap-2">
                <Button
                    type="button"
                    variant="ghost"
                    class="mr-auto"
                    data-testid="writing-assistant-back"
                    :disabled="busy || attachingVisuals"
                    @click="back"
                >
                    <IconArrowLeft class="size-4" />
                    {{ $t('posts.composer.assistant_back') }}
                </Button>
                <Button
                    v-if="suggestionAction === 'insert'"
                    type="button"
                    variant="outline"
                    data-testid="writing-assistant-regenerate"
                    :disabled="busy || attachingVisuals || !canSubmitToProvider"
                    @click="regenerate"
                >
                    <IconLoader2 v-if="busy" class="size-4 animate-spin" />
                    <IconRefresh v-else class="size-4" />
                    {{ $t('posts.composer.assistant_regenerate') }}
                </Button>
                <Button
                    v-if="allowVisuals && selectedVisualCount > 0"
                    type="button"
                    variant="outline"
                    data-testid="writing-assistant-attach-only"
                    :disabled="busy || attachingVisuals"
                    @click="attachOnly"
                >
                    <IconLoader2
                        v-if="attachingVisuals"
                        class="size-4 animate-spin"
                    />
                    Attach {{ selectedVisualCount }}
                    {{ selectedVisualCount === 1 ? 'image' : 'images' }}
                </Button>
                <Button
                    v-if="story"
                    type="button"
                    :disabled="busy || attachingVisuals"
                    @click="copyPlan"
                    >{{ copied ? 'Copied' : 'Copy frame plan' }}</Button
                >
                <Button
                    v-else-if="suggestionAction === 'insert'"
                    type="button"
                    data-testid="writing-assistant-insert"
                    :disabled="busy || attachingVisuals"
                    @click="accept"
                >
                    <IconLoader2
                        v-if="attachingVisuals"
                        class="size-4 animate-spin"
                    />
                    {{
                        initialPrompt
                            ? 'Open in composer'
                            : allowVisuals && selectedVisualCount > 0
                              ? `Insert + ${selectedVisualCount} ${selectedVisualCount === 1 ? 'image' : 'images'}`
                              : $t('posts.composer.assistant_insert')
                    }}
                </Button>
                <Button
                    v-else
                    type="button"
                    data-testid="writing-assistant-replace"
                    :disabled="busy || attachingVisuals"
                    @click="accept"
                >
                    <IconLoader2
                        v-if="attachingVisuals"
                        class="size-4 animate-spin"
                    />
                    {{
                        allowVisuals && selectedVisualCount > 0
                            ? `Replace + ${selectedVisualCount} ${selectedVisualCount === 1 ? 'image' : 'images'}`
                            : $t('posts.composer.assistant_replace')
                    }}
                </Button>
            </div>
        </template>

        <p
            v-if="error"
            role="alert"
            class="text-sm text-destructive"
            data-testid="writing-assistant-error"
        >
            {{ error }}
        </p>

        <div
            v-if="!initialPrompt && !story"
            class="mt-auto space-y-2 border-t pt-4 text-xs text-muted-foreground"
        >
            <p
                v-if="channel && channel.limit !== null"
                data-testid="writing-assistant-channel"
            >
                {{
                    $t('posts.composer.assistant_channel', {
                        platform: channel.label,
                        limit: formatNumber(channel.limit),
                    })
                }}
            </p>
            <p data-testid="writing-assistant-disclaimer">
                {{ $t('posts.composer.assistant_disclaimer') }}
            </p>
        </div>
    </div>
</template>
