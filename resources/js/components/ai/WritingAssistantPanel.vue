<script setup lang="ts">
import { useHttp, usePage } from '@inertiajs/vue3';
import {
    IconArrowLeft,
    IconLoader2,
    IconRefresh,
    IconSparkles,
} from '@tabler/icons-vue';
import { trans } from 'laravel-vue-i18n';
import { computed, onBeforeUnmount, ref } from 'vue';

import CharacterCounter from '@/components/CharacterCounter.vue';
import { Button } from '@/components/ui/button';
import { Textarea } from '@/components/ui/textarea';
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

const props = defineProps<{
    content: string;
    channel: AssistantChannel | null;
    initialPrompt?: string;
}>();

const emit = defineEmits<{
    insert: [text: string];
    replace: [text: string];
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

onBeforeUnmount(() => {
    http.cancel();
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
        screen.value = 'suggestion';
    } catch (exception) {
        error.value =
            extractErrorMessage(exception) ??
            trans('posts.composer.assistant_error');
    } finally {
        busy.value = false;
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
const accept = (): void => {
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
                :disabled="busy"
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
                <h4 class="text-sm font-medium">
                    {{
                        story
                            ? 'Story frames'
                            : $t('posts.composer.assistant_suggestion')
                    }}
                </h4>
                <p
                    class="rounded-md border bg-background p-3 text-sm whitespace-pre-wrap"
                    data-testid="writing-assistant-suggestion"
                >
                    {{ suggestion }}
                </p>
            </div>
            <div class="flex flex-wrap items-center justify-end gap-2">
                <Button
                    type="button"
                    variant="ghost"
                    class="mr-auto"
                    data-testid="writing-assistant-back"
                    :disabled="busy"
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
                    :disabled="busy || !canSubmitToProvider"
                    @click="regenerate"
                >
                    <IconLoader2 v-if="busy" class="size-4 animate-spin" />
                    <IconRefresh v-else class="size-4" />
                    {{ $t('posts.composer.assistant_regenerate') }}
                </Button>
                <Button
                    v-if="story"
                    type="button"
                    :disabled="busy"
                    @click="copyPlan"
                    >{{ copied ? 'Copied' : 'Copy frame plan' }}</Button
                >
                <Button
                    v-else-if="suggestionAction === 'insert'"
                    type="button"
                    data-testid="writing-assistant-insert"
                    :disabled="busy"
                    @click="accept"
                >
                    {{
                        initialPrompt
                            ? 'Open in composer'
                            : $t('posts.composer.assistant_insert')
                    }}
                </Button>
                <Button
                    v-else
                    type="button"
                    data-testid="writing-assistant-replace"
                    :disabled="busy"
                    @click="accept"
                >
                    {{ $t('posts.composer.assistant_replace') }}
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
