<script setup lang="ts">
import { Link, useHttp, usePage } from '@inertiajs/vue3';
import {
    IconLoader2,
    IconRefresh,
    IconSparkles,
    IconX,
} from '@tabler/icons-vue';
import { trans } from 'laravel-vue-i18n';
import { computed, onBeforeUnmount, ref, watch } from 'vue';

import { Button } from '@/components/ui/button';
import {
    Dialog,
    DialogClose,
    DialogContent,
    DialogDescription,
    DialogFooter,
    DialogHeader,
    DialogTitle,
    DialogTrigger,
} from '@/components/ui/dialog';
import { Textarea } from '@/components/ui/textarea';
import { extractErrorMessage } from '@/lib/httpError';
import { generate } from '@/routes/app/create/ideas';
import { index as brainStudio } from '@/routes/goodform/brain';
import type { IdeaDraft } from '@/types/idea';

const emit = defineEmits<{
    use: [idea: IdeaDraft];
}>();
const props = defineProps<{
    usesChatGptPlan: boolean;
    brandConfigured: boolean;
    channels: { id: string; label: string }[];
}>();
type Suggestion = IdeaDraft & {
    sources?: {
        id: string;
        excerpt: string;
        content_type: string;
        published_at: string;
    }[];
};
const onlyChannel = (): string =>
    props.channels.length === 1 ? props.channels[0].id : '';

const open = ref(false);
const error = ref('');
const idea = ref<Suggestion | null>(null);
let requestId = 0;

const http = useHttp<
    {
        business: string;
        audience: string;
        notes: string;
        chatgpt_consent: boolean;
        workspace_consent: boolean;
        channel_id: string;
        include_brand_profile: boolean;
    },
    Suggestion
>({
    business: '',
    audience: '',
    notes: '',
    chatgpt_consent: false,
    workspace_consent: false,
    channel_id: '',
    include_brand_profile: false,
});

watch(open, (isOpen) => {
    requestId++;
    http.cancel();

    if (!isOpen) {
        return;
    }

    error.value = '';
    idea.value = null;
    http.business = '';
    http.audience = '';
    http.notes = '';
    http.channel_id = onlyChannel();
    http.include_brand_profile = props.brandConfigured;
    http.workspace_consent = false;
    http.chatgpt_consent = false;
    http.clearErrors();
});

const closeDialog = (): void => {
    open.value = false;
};

onBeforeUnmount(() => {
    http.cancel();
});

const page = usePage();
const allowIdeas = computed(
    () =>
        props.usesChatGptPlan && page.props.chatGptPermissions?.ideas === true,
);
const sharingContext = computed(
    () => http.include_brand_profile || Boolean(http.channel_id),
);
watch(
    () => [http.include_brand_profile, http.channel_id],
    () => {
        http.workspace_consent = false;
    },
);
const canSubmit = computed(
    () =>
        !http.processing &&
        (http.include_brand_profile ||
            (http.business.trim().length > 0 &&
                http.audience.trim().length > 0)) &&
        (allowIdeas.value ||
            !(sharingContext.value || props.usesChatGptPlan) ||
            http.workspace_consent),
);

const submit = async (): Promise<void> => {
    if (!canSubmit.value) {
        return;
    }

    error.value = '';
    http.cancel();
    const currentRequest = ++requestId;
    http.chatgpt_consent = props.usesChatGptPlan && http.workspace_consent;

    try {
        const result = await http.post(generate.url());

        if (currentRequest !== requestId) {
            return;
        }

        if (!result) {
            error.value =
                Object.values(http.errors)[0] ??
                trans('create.ideas.errors.generate_failed');

            return;
        }

        idea.value = result;
        http.workspace_consent = false;
    } catch (exception) {
        if (currentRequest !== requestId) {
            return;
        }

        error.value =
            extractErrorMessage(exception) ??
            trans('create.ideas.errors.generate_failed');
    }
};

const useIdea = (): void => {
    if (!idea.value) {
        return;
    }

    const chosen = idea.value;
    open.value = false;
    emit('use', chosen);
};
</script>

<template>
    <Dialog v-model:open="open">
        <DialogTrigger as-child>
            <Button
                variant="ghost"
                class="bg-primary-subtle text-primary-text hover:bg-primary-subtle/80 max-sm:w-8 max-sm:px-0"
                :aria-label="$t('create.ideas.generate.title')"
                data-testid="ideas-generate"
            >
                <IconSparkles class="size-4" />
                <span class="max-sm:sr-only">{{
                    $t('create.ideas.generate.title')
                }}</span>
            </Button>
        </DialogTrigger>
        <DialogContent
            :show-close-button="false"
            class="top-0 left-0 flex h-dvh max-h-dvh w-screen max-w-none translate-x-0 translate-y-0 flex-col gap-0 overflow-hidden rounded-none p-0 sm:top-1/2 sm:left-1/2 sm:h-auto sm:max-h-[85dvh] sm:w-full sm:max-w-lg sm:translate-x-[-50%] sm:translate-y-[-50%] sm:gap-4 sm:overflow-y-auto sm:rounded-2xl sm:px-6 sm:pt-6 sm:pb-4"
            data-testid="ideas-generate-dialog"
        >
            <DialogHeader
                class="shrink-0 px-6 pe-14 pt-6 pb-4 text-left sm:p-0"
            >
                <DialogTitle>{{
                    $t('create.ideas.generate.title')
                }}</DialogTitle>
                <DialogDescription v-if="usesChatGptPlan">
                    Generate ideas with your connected ChatGPT plan.
                    <Link :href="brainStudio.url()" class="underline">
                        Manage ChatGPT connection
                    </Link>
                </DialogDescription>
                <DialogDescription v-else-if="!idea">
                    {{ $t('create.ideas.generate.intro') }}
                </DialogDescription>
            </DialogHeader>
            <DialogClose
                class="absolute end-4 top-4 z-20 flex size-8 items-center justify-center rounded-lg text-foreground transition-control hover:bg-accent focus-visible:outline-2 focus-visible:outline-offset-1 focus-visible:outline-ring sm:hidden"
                :aria-label="$t('common.close')"
                data-testid="ideas-generate-close"
            >
                <IconX class="size-4" />
            </DialogClose>

            <div
                v-if="idea"
                class="flex min-h-0 flex-1 flex-col sm:flex-none sm:gap-4"
            >
                <div
                    class="min-h-0 flex-1 space-y-4 overflow-y-auto px-6 sm:flex-none sm:overflow-visible sm:px-0"
                >
                    <div
                        class="space-y-2 rounded-lg border bg-muted/40 p-4 sm:max-h-[50vh] sm:overflow-y-auto"
                        data-testid="ideas-generate-result"
                    >
                        <p
                            class="font-semibold break-words"
                            data-testid="ideas-generate-result-title"
                        >
                            {{ idea.title }}
                        </p>
                        <p
                            v-if="idea.body"
                            class="text-sm break-words whitespace-pre-line text-muted-foreground"
                            data-testid="ideas-generate-result-body"
                        >
                            {{ idea.body }}
                        </p>
                    </div>

                    <div v-if="idea.sources?.length" class="space-y-1 text-sm">
                        <strong>Posts behind this idea</strong>
                        <ul class="list-disc ps-5">
                            <li v-for="source in idea.sources" :key="source.id">
                                {{ source.content_type }} ·
                                {{
                                    new Date(
                                        source.published_at,
                                    ).toLocaleDateString()
                                }}
                                · {{ source.excerpt }}
                            </li>
                        </ul>
                    </div>
                    <p
                        v-if="error"
                        role="alert"
                        class="text-sm text-destructive"
                        data-testid="ideas-generate-error"
                    >
                        {{ error }}
                    </p>

                    <label
                        v-if="
                            !allowIdeas && (usesChatGptPlan || sharingContext)
                        "
                        class="flex items-start gap-2 text-sm"
                    >
                        <input
                            v-model="http.workspace_consent"
                            type="checkbox"
                            class="mt-1"
                            :disabled="http.processing"
                        />
                        Send the same selections again for another idea.
                    </label>
                    <p class="text-xs text-muted-foreground">
                        {{ $t('posts.composer.assistant_disclaimer') }}
                    </p>
                </div>

                <DialogFooter class="mx-2 mb-2 shrink-0 sm:-mx-4 sm:-mb-2">
                    <Button
                        type="button"
                        variant="outline"
                        data-testid="ideas-generate-cancel"
                        @click="closeDialog"
                    >
                        {{ $t('common.cancel') }}
                    </Button>
                    <Button
                        type="button"
                        variant="outline"
                        :disabled="!canSubmit"
                        :aria-label="$t('create.ideas.generate.again')"
                        data-testid="ideas-generate-again"
                        @click="submit"
                    >
                        <IconLoader2
                            v-if="http.processing"
                            class="size-4 animate-spin"
                        />
                        <IconRefresh v-else class="size-4" />
                        <span class="max-sm:sr-only">{{
                            $t('create.ideas.generate.again')
                        }}</span>
                    </Button>
                    <Button
                        type="button"
                        :disabled="http.processing"
                        data-testid="ideas-generate-use"
                        @click="useIdea"
                    >
                        {{ $t('create.ideas.generate.use') }}
                    </Button>
                </DialogFooter>
            </div>

            <form
                v-else
                class="flex min-h-0 flex-1 flex-col sm:flex-none sm:gap-4"
                @submit.prevent="submit"
            >
                <div
                    class="min-h-0 flex-1 space-y-4 overflow-y-auto px-6 sm:flex-none sm:overflow-visible sm:px-0"
                >
                    <label
                        v-if="brandConfigured"
                        class="flex items-center gap-2 text-sm"
                    >
                        <input
                            v-model="http.include_brand_profile"
                            type="checkbox"
                            :disabled="http.processing"
                        />
                        Use my saved brand profile for the business and audience
                    </label>
                    <label v-if="channels.length" class="grid gap-1 text-sm">
                        Channel history
                        <select
                            v-model="http.channel_id"
                            :disabled="http.processing"
                            class="rounded-md border bg-background p-2"
                        >
                            <option value="">Skip channel history</option>
                            <option
                                v-for="channel in channels"
                                :key="channel.id"
                                :value="channel.id"
                            >
                                {{ channel.label }}
                            </option>
                        </select>
                    </label>
                    <div class="space-y-1.5">
                        <label
                            for="ideas-generate-audience"
                            class="block text-sm font-medium"
                        >
                            {{ $t('create.ideas.generate.audience_label') }}
                        </label>
                        <Textarea
                            id="ideas-generate-audience"
                            v-model="http.audience"
                            class="min-h-16 bg-background"
                            :placeholder="
                                $t('create.ideas.generate.audience_placeholder')
                            "
                            :disabled="http.processing"
                            data-testid="ideas-generate-audience"
                        />
                    </div>

                    <div class="space-y-1.5">
                        <label
                            for="ideas-generate-business"
                            class="block text-sm font-medium"
                        >
                            {{ $t('create.ideas.generate.business_label') }}
                        </label>
                        <Textarea
                            id="ideas-generate-business"
                            v-model="http.business"
                            class="min-h-16 bg-background"
                            :placeholder="
                                $t('create.ideas.generate.business_placeholder')
                            "
                            :disabled="http.processing"
                            data-testid="ideas-generate-business"
                        />
                    </div>

                    <div class="space-y-1.5">
                        <label
                            for="ideas-generate-notes"
                            class="block text-sm font-medium"
                        >
                            {{ $t('create.ideas.generate.notes_label') }}
                        </label>
                        <Textarea
                            id="ideas-generate-notes"
                            v-model="http.notes"
                            class="min-h-16 bg-background"
                            :placeholder="
                                $t('create.ideas.generate.notes_placeholder')
                            "
                            :disabled="http.processing"
                            data-testid="ideas-generate-notes"
                        />
                    </div>

                    <p
                        v-if="error"
                        role="alert"
                        class="text-sm text-destructive"
                        data-testid="ideas-generate-error"
                    >
                        {{ error }}
                    </p>

                    <label
                        v-if="
                            !allowIdeas && (usesChatGptPlan || sharingContext)
                        "
                        class="flex items-start gap-2 text-sm"
                    >
                        <input
                            v-model="http.workspace_consent"
                            type="checkbox"
                            :disabled="http.processing"
                            class="mt-1"
                        />
                        <span
                            >Send my answers<span
                                v-if="http.include_brand_profile"
                            >
                                and saved brand profile</span
                            ><span v-if="http.channel_id"
                                >, up to eight post excerpts and metrics,
                                measured experiments, saved audience insights
                                and reference notes</span
                            >
                            to
                            {{
                                usesChatGptPlan
                                    ? 'OpenAI using my ChatGPT plan'
                                    : 'the configured AI provider'
                            }}
                            to generate this idea.</span
                        >
                    </label>
                    <p class="text-xs text-muted-foreground">
                        {{ $t('posts.composer.assistant_disclaimer') }}
                    </p>
                </div>

                <DialogFooter class="mx-2 mb-2 shrink-0 sm:-mx-4 sm:-mb-2">
                    <Button
                        type="button"
                        variant="outline"
                        data-testid="ideas-generate-cancel"
                        @click="closeDialog"
                    >
                        {{ $t('common.cancel') }}
                    </Button>
                    <Button
                        type="submit"
                        :disabled="!canSubmit"
                        data-testid="ideas-generate-submit"
                    >
                        <IconLoader2
                            v-if="http.processing"
                            class="size-4 animate-spin"
                        />
                        <IconSparkles v-else class="size-4" />
                        {{ $t('create.ideas.generate.submit') }}
                    </Button>
                </DialogFooter>
            </form>
        </DialogContent>
    </Dialog>
</template>
