<script setup lang="ts">
import { Head, Link, router, useForm, useHttp, usePage } from '@inertiajs/vue3';
import { IconArrowRight } from '@tabler/icons-vue';
import OpenaiChatgpt from '@thesvg/vue/openai-chatgpt';
import { computed, onMounted, onUnmounted, ref, watch } from 'vue';

import BrainQualityReview from '@/components/goodform/BrainQualityReview.vue';
import { Badge } from '@/components/ui/badge';
import { Button } from '@/components/ui/button';
import { Input } from '@/components/ui/input';
import { Textarea } from '@/components/ui/textarea';
import { jsonHeaders } from '@/composables/useAgentNative';
import { useConnectChannelDialog } from '@/composables/useConnectChannelDialog';
import { openPostComposer } from '@/composables/useGlobalPostComposer';
import { useWorkspaceAbilities } from '@/composables/useWorkspaceAbilities';
import AppLayout from '@/layouts/AppLayout.vue';
import {
    DESIGN_VIBES,
    visualToPngFile,
    type DesignVibe,
    type GeneratedVisualsResponse,
} from '@/lib/aiVisuals';
import { filled } from '@/lib/helpers';
import { edit as editPost } from '@/routes/app/posts';
import { draft, generate, index, prepare } from '@/routes/goodform/brain';
import {
    destroy as removeBrandProfile,
    store as saveBrandProfile,
} from '@/routes/goodform/brain/brand-profile';
import { connect, disconnect } from '@/routes/goodform/brain/chatgpt';
import type {
    BrainCandidateId,
    BrainEvidence,
    BrainFeedback,
    BrainFormat,
    BrainRun,
    BrainStatus,
} from '@/types/goodform-brain';

interface SourceOption {
    id: string;
    channel_id: string;
    format: string;
    label: string;
    published_at: string;
    has_image: boolean;
}

const props = defineProps<{
    recentSources: SourceOption[];
    selection: {
        channel_id: string | null;
        experiment: boolean;
        source: SourceOption | null;
    };
    provider: {
        provider: string;
        model: string;
        configured: boolean;
        local?: boolean;
    };
    chatgpt: {
        email: string | null;
        connected: boolean;
        manage_usage_url: string;
    } | null;
    channelOptions: { id: string; label: string; platform: string }[];
    brandProfile: { configured: boolean; can_manage: boolean };
    run: BrainRun | null;
    history: {
        id: string;
        format: BrainFormat;
        status: BrainStatus;
        created_at: string;
    }[];
}>();

const formats: Record<BrainFormat, string> = {
    video: 'Video',
    carousel: 'Carousel',
    story: 'Story',
    image: 'Image post',
    reel: 'Reel',
    tweet: 'Short text post',
    livestream: 'Livestream',
    ad: 'Ad brief',
    collaboration: 'Collaboration',
};

const statuses: Record<BrainStatus, string> = {
    prepared: 'Ready for review',
    running: 'Generating',
    complete: 'Directions ready',
    failed: 'Generation failed',
};

const { canManageAccounts } = useWorkspaceAbilities();
const { open: openConnectDialog } = useConnectChannelDialog();
const selectedFormat = (): BrainFormat => {
    const format = props.selection.source?.format;
    if (format && Object.prototype.hasOwnProperty.call(formats, format))
        return format as BrainFormat;
    return 'video';
};
const brief = useForm({
    format: selectedFormat(),
    niche: props.selection.experiment
        ? 'The audience described in the brand brief and channel history.'
        : '',
    voice: props.selection.experiment
        ? 'Follow the saved brand guidance. Flag any assumptions.'
        : '',
    goal: props.selection.experiment
        ? 'Find one measurable improvement for the next post.'
        : '',
    brief: props.selection.experiment
        ? 'Design an experiment informed by the selected account’s actual results. Cite the evidence, change one thing, and explain how to measure the result.'
        : '',
    channel_id: props.selection.channel_id ?? '',
    source_id: props.selection.source?.id ?? '',
    include_visual: false,
    include_brand_profile: true,
    include_trends: false,
});
const brandUpload = useForm<{
    brand_file: File | null;
    brand_markdown: string;
}>({ brand_file: null, brand_markdown: '' });
const brandRemoval = useForm({});
const brandFileInput = ref<HTMLInputElement | null>(null);
const pagePermissions = usePage();
const allowBrief = computed(
    () =>
        props.run?.provider === 'chatgpt-plan' &&
        pagePermissions.props.chatGptPermissions?.brain === true,
);
const generation = useForm({ consent: false, brief_hash: '' });
const chatgptConnection = useForm<{ chatgpt?: string }>({});
const chatgptSignIn = useHttp<
    Record<string, never>,
    { authorization_url: string }
>({});
const chatgptSignInUrl = ref<string>();
const chatgptSignInError = ref(false);
const checkingConnection = ref(false);
const creation = useForm({
    candidate_id: 'A' as BrainCandidateId,
    channel_id: '',
});

const choices = computed(() => {
    const recent = props.recentSources.filter(
        (item) => item.channel_id === brief.channel_id,
    );
    const source = props.selection.source;
    if (
        source?.channel_id === brief.channel_id &&
        !recent.some((item) => item.id === source.id)
    )
        return [source, ...recent];
    return recent;
});
const selectedSource = computed(() =>
    choices.value.find((item) => item.id === brief.source_id),
);
watch(
    () => brief.source_id,
    () => {
        brief.include_visual = false;
    },
);
watch(
    () => brief.channel_id,
    (id) => {
        brief.include_visual = false;
        brief.source_id =
            id === props.selection.channel_id
                ? (props.selection.source?.id ?? '')
                : '';
    },
);

const hasChannels = computed(() => filled(props.channelOptions));
const hasHistory = computed(() => filled(props.history));
const providerLabel = computed(() => {
    const id = (props.provider.provider ?? '').trim();
    if (id === 'chatgpt-plan') return 'ChatGPT plan';
    if (id === 'ollama' || props.provider.local) return 'Local Ollama';
    switch (id) {
        case 'openai':
            return 'OpenAI API';
        case 'gemini':
            return 'Gemini API';
        case 'anthropic':
            return 'Anthropic API';
        case 'openrouter':
            return 'OpenRouter API';
        default:
            return id ? `${id} API` : 'AI provider';
    }
});
const prettyBrief = computed(() => JSON.stringify(props.run?.brief, null, 2));
const isPrepared = computed(() => props.run?.status === 'prepared');
const isRunning = computed(() => props.run?.status === 'running');
watch(
    isRunning,
    (running, _, cleanup) => {
        if (!running || typeof window === 'undefined') return;
        const timer = window.setInterval(
            () => router.reload({ only: ['run', 'history'] }),
            3500,
        );
        cleanup(() => window.clearInterval(timer));
    },
    { immediate: true },
);
watch(
    () => (props.run?.result ? props.run.id : null),
    (result) => {
        if (result && typeof window !== 'undefined')
            window.requestAnimationFrame(() =>
                document
                    .getElementById('creative-directions')
                    ?.scrollIntoView({ block: 'start' }),
            );
    },
    { immediate: true, flush: 'post' },
);
const isFailed = computed(() => props.run?.status === 'failed');
const canSendBrief = computed(() => {
    if (!props.run?.can_generate) {
        return false;
    }

    return allowBrief.value || generation.consent;
});

const hasDraftChannel = computed(() => filled(creation.channel_id));

watch(
    () => props.run?.id,
    () => {
        generation.reset();
        generation.clearErrors();
        creation.reset();
        creation.clearErrors();
        const channelId = props.run?.brief.channel_id;
        if (
            props.channelOptions.some((channel) => channel.id === channelId) &&
            filled(channelId)
        ) {
            creation.channel_id = channelId;
        }
    },
    { immediate: true },
);

const submitBrief = (): void => {
    brief.post(prepare.url(), { preserveScroll: true, errorBag: 'brainBrief' });
};

const selectBrandFile = (event: Event): void => {
    brandUpload.brand_file =
        (event.target as HTMLInputElement).files?.[0] ?? null;
    brandUpload.clearErrors('brand_file');
};

const uploadBrandProfile = (): void => {
    brandUpload.post(saveBrandProfile.url(), {
        preserveScroll: true,
        errorBag: 'brandProfile',
        onSuccess: () => {
            brandUpload.reset();
            if (brandFileInput.value) {
                brandFileInput.value.value = '';
            }
        },
    });
};

const refreshConnection = (): void => {
    if (!props.chatgpt || checkingConnection.value) {
        return;
    }

    checkingConnection.value = true;
    router.reload({
        only: ['chatgpt', 'provider', 'run', 'chatGptPermissions'],
        onSuccess: () => {
            if (props.chatgpt?.connected) {
                chatgptSignInUrl.value = undefined;
            }
        },
        onFinish: () => {
            checkingConnection.value = false;
        },
    });
};

onMounted(() => window.addEventListener('focus', refreshConnection));
onUnmounted(() => window.removeEventListener('focus', refreshConnection));

const startChatGptSignIn = async (): Promise<void> => {
    chatgptSignInUrl.value = undefined;
    chatgptSignInError.value = false;
    chatgptConnection.clearErrors('chatgpt');

    try {
        const { authorization_url: url } = await chatgptSignIn.post(
            connect.url(),
        );
        chatgptSignInUrl.value = url;
        window.location.assign(url);
    } catch {
        chatgptSignInError.value = true;
    }
};

const sendBrief = (): void => {
    if (!props.run || !canSendBrief.value) {
        return;
    }

    generation.brief_hash = props.run.brief_hash;
    generation.post(generate.url(props.run.id), {
        preserveScroll: true,
        errorBag: 'brainGeneration',
    });
};

const createDraft = (id: BrainCandidateId): void => {
    if (!props.run || !hasDraftChannel.value) {
        return;
    }

    creation.candidate_id = id;
    creation.post(draft.url(props.run.id), { errorBag: 'brainDraft' });
};

const creating = (id: BrainCandidateId): boolean =>
    creation.processing && creation.candidate_id === id;

const visualVibe = ref<DesignVibe>('editorial');
const generatingVisualCandidate = ref<BrainCandidateId | null>(null);
const visualError = ref('');

const openCandidateWithVisuals = async (candidate: {
    id: BrainCandidateId;
    title: string;
    hook: string;
    publishable_text: string;
}): Promise<void> => {
    if (generatingVisualCandidate.value !== null) return;
    generatingVisualCandidate.value = candidate.id;
    visualError.value = '';
    try {
        const res = await fetch('/posts/ai/visuals', {
            method: 'POST',
            headers: jsonHeaders(),
            body: JSON.stringify({
                caption: candidate.publishable_text,
                prompt: `${candidate.title}: ${candidate.hook}`,
                vibe: visualVibe.value,
                aspect_ratio: '4:5',
                count: 3,
                chatgpt_consent: true,
            }),
        });
        const data = (await res.json()) as Partial<GeneratedVisualsResponse> & {
            message?: string;
        };
        if (!res.ok || !Array.isArray(data.images)) {
            throw new Error(data.message || 'Could not generate visuals right now.');
        }
        const files = await Promise.all(
            data.images.map((item, idx) => visualToPngFile(item, idx)),
        );
        openPostComposer({
            socialAccountIds: creation.channel_id ? [creation.channel_id] : [],
            draft: {
                content: candidate.publishable_text,
                media: [],
                scheduled_at: null,
                label_ids: [],
                files,
            },
        });
    } catch (err) {
        visualError.value =
            err instanceof Error ? err.message : 'Could not generate visuals right now.';
    } finally {
        generatingVisualCandidate.value = null;
    }
};

const getHistoryUrl = (id: string): string => index.url({ query: { run: id } });

const getDraftUrl = (id: BrainCandidateId): string | null => {
    const draftId = props.run?.draft_ids[id];
    if (filled(draftId)) {
        return editPost.url(draftId);
    }

    return null;
};

const getFeedback = (id: BrainCandidateId): BrainFeedback | undefined =>
    props.run?.feedback.find((review) => review.candidate_id === id);

const getFeedbackKey = (id: BrainCandidateId): string => {
    const saved = getFeedback(id);
    if (saved) {
        return saved.id;
    }

    return id;
};

const getEvidence = (ids: string[]): BrainEvidence[] => {
    if (!props.run) {
        return [];
    }

    return props.run.brief.evidence.filter((item) => ids.includes(item.id));
};

const evidenceLabel = (item: BrainEvidence): string => {
    if (filled(item.title)) {
        return item.title;
    }

    if (filled(item.excerpt)) {
        return item.excerpt;
    }

    return item.id;
};

const dateLabel = (value: string): string => new Date(value).toLocaleString();
</script>

<template>
    <AppLayout full-width>
        <Head title="Brain Studio" />
        <main
            class="mx-auto flex w-full max-w-6xl flex-col gap-6 px-4 py-8 md:px-8"
        >
            <header class="max-w-2xl">
                <h1 class="font-heading text-3xl font-semibold tracking-tight">
                    Brain Studio
                </h1>
                <p class="mt-2 text-sm text-muted-foreground">
                    Choose a post and a format to compare three ideas for your
                    next draft.
                </p>
            </header>

            <div class="divide-y border-y">
                <details
                    v-if="chatgpt"
                    :open="
                        !provider.configured ||
                        chatgptSignInError ||
                        !!chatgptConnection.errors.chatgpt
                    "
                    class="space-y-3 py-4"
                >
                    <summary class="cursor-pointer text-sm font-medium">
                        ChatGPT
                        <span class="ms-2 font-normal text-muted-foreground">{{
                            provider.configured
                                ? provider.model
                                : 'Connection required'
                        }}</span>
                    </summary>
                    <div>
                        <p
                            v-if="provider.configured"
                            class="text-sm text-muted-foreground"
                        >
                            Connected<span v-if="chatgpt.email">
                                · {{ chatgpt.email }}</span
                            >
                        </p>
                        <p
                            v-else-if="chatgpt.connected"
                            class="text-sm text-muted-foreground"
                        >
                            Plan usage is unavailable. Check your ChatGPT
                            settings, then reconnect.
                        </p>
                        <p v-else class="text-sm text-muted-foreground">
                            Use your ChatGPT plan to generate directions from a
                            brief you choose to share.
                        </p>
                    </div>
                    <div class="flex flex-wrap items-center gap-2">
                        <Button
                            v-if="!chatgpt.connected"
                            data-oai-siwc-button
                            class="bg-black text-white hover:bg-black/85"
                            :loading="chatgptSignIn.processing"
                            @click="startChatGptSignIn"
                        >
                            <OpenaiChatgpt class="size-4" aria-hidden="true" />
                            Continue with ChatGPT
                        </Button>
                        <Button
                            v-if="!provider.configured"
                            variant="outline"
                            :loading="checkingConnection"
                            @click="refreshConnection"
                        >
                            Check connection
                        </Button>
                        <Button
                            v-if="chatgpt.connected"
                            variant="ghost"
                            :loading="chatgptSignIn.processing"
                            :disabled="chatgptConnection.processing"
                            @click="startChatGptSignIn"
                        >
                            Reconnect
                        </Button>
                        <Button
                            v-if="chatgpt.connected"
                            variant="outline"
                            :loading="chatgptConnection.processing"
                            :disabled="chatgptSignIn.processing"
                            @click="chatgptConnection.delete(disconnect.url())"
                        >
                            Disconnect
                        </Button>
                        <a
                            :href="chatgpt.manage_usage_url"
                            target="_blank"
                            rel="noopener noreferrer"
                            class="px-2 text-sm underline"
                        >
                            Manage usage
                        </a>
                    </div>
                    <p
                        v-if="chatgptSignInUrl"
                        class="text-sm text-muted-foreground"
                        role="status"
                    >
                        Finish signing in in your browser, then return to
                        Goodform.
                        <a :href="chatgptSignInUrl" class="underline"
                            >Open ChatGPT sign-in again</a
                        >
                    </p>
                    <p
                        v-if="chatgptSignInError"
                        class="text-sm text-destructive"
                        role="alert"
                    >
                        Goodform couldn’t open ChatGPT sign-in. Try again in a
                        moment.
                    </p>
                    <p
                        v-if="chatgptConnection.errors.chatgpt"
                        class="text-sm text-destructive"
                        role="alert"
                    >
                        {{ chatgptConnection.errors.chatgpt }}
                    </p>
                </details>

                <section
                    v-else
                    class="space-y-2 py-4 text-sm"
                    :class="{ 'border-dashed': !provider.configured }"
                    role="status"
                >
                    <div
                        class="flex flex-wrap items-center justify-between gap-2"
                    >
                        <p class="font-medium text-foreground">
                            {{ providerLabel
                            }}<span
                                v-if="provider.configured && provider.model"
                                class="font-normal text-muted-foreground"
                            >
                                · {{ provider.model }}</span
                            >
                        </p>
                        <Badge
                            :variant="
                                provider.configured ? 'success' : 'secondary'
                            "
                        >
                            {{
                                provider.configured
                                    ? 'Active'
                                    : 'Setup required'
                            }}
                        </Badge>
                    </div>
                    <p
                        v-if="!provider.configured"
                        class="text-muted-foreground"
                    >
                        You can prepare a brief now. Configure an API key (<code
                            class="text-xs"
                            >OPENAI_API_KEY</code
                        >, <code class="text-xs">GEMINI_API_KEY</code>, or
                        <code class="text-xs">ANTHROPIC_API_KEY</code> +
                        <code class="text-xs">GOODFORM_BRAIN_PROVIDER</code>),
                        ChatGPT Plan (<code class="text-xs"
                            >GOODFORM_CHATGPT_PLAN=true</code
                        >
                        on local Mac), or Local Ollama (<code class="text-xs"
                            >GOODFORM_BRAIN_PROVIDER=ollama</code
                        >,
                        <code class="text-xs"
                            >OLLAMA_URL=http://127.0.0.1:11434/v1</code
                        >,
                        <code class="text-xs">OLLAMA_TEXT_MODEL=qwen3:8b</code>)
                        before generating directions.
                    </p>
                </section>

                <details
                    class="space-y-4 py-4"
                    :open="brandUpload.hasErrors || brandRemoval.hasErrors"
                >
                    <summary class="cursor-pointer text-sm font-medium">
                        Brand profile
                        <span
                            role="status"
                            class="ms-2 font-normal text-muted-foreground"
                            >{{
                                brandProfile.configured
                                    ? 'Saved in this workspace'
                                    : 'No profile saved'
                            }}</span
                        >
                    </summary>
                    <p
                        v-if="brandProfile.can_manage"
                        class="max-w-xl text-sm text-muted-foreground"
                    >
                        Upload or paste Markdown with your audience, voice and
                        guidelines. You can review it in the brief before
                        sharing.
                    </p>
                    <p v-else class="text-sm text-muted-foreground">
                        A workspace admin can update the brand profile.
                    </p>
                    <form
                        v-if="brandProfile.can_manage"
                        class="space-y-3"
                        @submit.prevent="uploadBrandProfile"
                    >
                        <label
                            class="grid max-w-md gap-1.5 text-sm font-medium"
                        >
                            Brand Markdown file
                            <input
                                ref="brandFileInput"
                                type="file"
                                accept=".md"
                                aria-describedby="brand-file-help"
                                :aria-invalid="
                                    Boolean(brandUpload.errors.brand_file)
                                "
                                :disabled="
                                    Boolean(
                                        brandUpload.brand_markdown.trim(),
                                    ) ||
                                    brandUpload.processing ||
                                    brandRemoval.processing
                                "
                                class="w-full rounded-md border border-input bg-background px-2 py-1.5 text-sm file:mr-3 file:rounded-sm file:border-0 file:bg-muted file:px-2 file:py-1 file:text-sm file:text-foreground"
                                @change="selectBrandFile"
                            />
                            <span
                                id="brand-file-help"
                                class="text-xs font-normal text-muted-foreground"
                            >
                                UTF-8 .md file, up to 24 KB.
                            </span>
                        </label>
                        <label class="grid gap-1.5 text-sm font-medium">
                            Or paste your brand Markdown
                            <Textarea
                                v-model="brandUpload.brand_markdown"
                                rows="4"
                                maxlength="24576"
                                :disabled="
                                    Boolean(brandUpload.brand_file) ||
                                    brandUpload.processing ||
                                    brandRemoval.processing
                                "
                                placeholder="# Brand overview"
                            />
                        </label>
                        <p
                            v-if="brandUpload.errors.brand_markdown"
                            class="text-sm text-destructive"
                            role="alert"
                        >
                            {{ brandUpload.errors.brand_markdown }}
                        </p>
                        <p
                            v-if="brandUpload.errors.brand_file"
                            class="text-sm text-destructive"
                            role="alert"
                        >
                            {{ brandUpload.errors.brand_file }}
                        </p>
                        <div class="flex flex-wrap gap-2">
                            <Button
                                type="submit"
                                :loading="brandUpload.processing"
                                :disabled="
                                    (!brandUpload.brand_file &&
                                        !brandUpload.brand_markdown.trim()) ||
                                    brandRemoval.processing
                                "
                            >
                                {{
                                    brandProfile.configured
                                        ? 'Replace brand profile'
                                        : 'Save brand profile'
                                }}
                            </Button>
                            <Button
                                v-if="brandProfile.configured"
                                type="button"
                                variant="outline"
                                :disabled="brandUpload.processing"
                                :loading="brandRemoval.processing"
                                @click="
                                    brandRemoval.delete(
                                        removeBrandProfile.url(),
                                        {
                                            preserveScroll: true,
                                        },
                                    )
                                "
                            >
                                Remove brand profile
                            </Button>
                        </div>
                    </form>
                </details>
            </div>

            <div
                class="grid items-start gap-8 lg:grid-cols-[minmax(0,2fr)_minmax(15rem,1fr)]"
            >
                <form class="min-w-0 space-y-5" @submit.prevent="submitBrief">
                    <h2 class="text-lg font-semibold">Creative brief</h2>
                    <div class="grid gap-3 sm:grid-cols-2">
                        <label class="grid gap-1.5 text-sm font-medium">
                            Format
                            <select
                                v-model="brief.format"
                                class="h-9 rounded-md border border-input bg-background px-2 text-sm"
                            >
                                <option
                                    v-for="(label, value) in formats"
                                    :key="value"
                                    :value="value"
                                >
                                    {{ label }}
                                </option>
                            </select>
                        </label>
                        <label class="grid gap-1.5 text-sm font-medium">
                            Channel history
                            <select
                                v-model="brief.channel_id"
                                class="h-9 rounded-md border border-input bg-background px-2 text-sm"
                            >
                                <option value="">No channel history</option>
                                <option
                                    v-for="channel in channelOptions"
                                    :key="channel.id"
                                    :value="channel.id"
                                >
                                    {{ channel.label }} · {{ channel.platform }}
                                </option>
                            </select>
                        </label>
                    </div>
                    <p
                        v-if="!hasChannels"
                        class="text-sm text-muted-foreground"
                    >
                        Connect a channel to use the history and metrics its
                        provider makes available.
                    </p>
                    <Button
                        v-if="!hasChannels && canManageAccounts"
                        type="button"
                        variant="outline"
                        size="sm"
                        @click="openConnectDialog()"
                    >
                        Connect a channel
                    </Button>
                    <label class="grid gap-1.5 text-sm font-medium">
                        Niche
                        <Input v-model="brief.niche" required maxlength="200" />
                    </label>
                    <label class="grid gap-1.5 text-sm font-medium">
                        Voice
                        <Input
                            v-model="brief.voice"
                            required
                            maxlength="1000"
                        />
                    </label>
                    <label class="grid gap-1.5 text-sm font-medium">
                        Goal
                        <Input v-model="brief.goal" required maxlength="200" />
                    </label>
                    <label class="grid gap-1.5 text-sm font-medium">
                        Audience, topic, and production constraints
                        <Textarea
                            v-model="brief.brief"
                            required
                            maxlength="2500"
                            rows="4"
                        />
                    </label>
                    <label
                        v-if="choices.length"
                        class="grid gap-1.5 text-sm font-medium"
                    >
                        Post to study
                        <select
                            v-model="brief.source_id"
                            class="h-9 rounded-md border border-input bg-background px-2 text-sm"
                        >
                            <option value="">Use recent channel history</option>
                            <option
                                v-for="source in choices"
                                :key="source.id"
                                :value="source.id"
                            >
                                {{ source.format }} ·
                                {{
                                    new Date(
                                        source.published_at,
                                    ).toLocaleDateString()
                                }}
                                · {{ source.label }}
                            </option>
                        </select>
                    </label>
                    <label
                        v-if="selectedSource?.has_image"
                        class="flex items-start gap-2 text-sm"
                    >
                        <input
                            v-model="brief.include_visual"
                            type="checkbox"
                            class="mt-1"
                        />
                        Include the selected Instagram image preview for visual
                        analysis. The AI provider will receive its temporary
                        image link when you confirm.
                    </label>
                    <label
                        v-if="brandProfile.configured"
                        class="flex items-start gap-2 text-sm"
                    >
                        <input
                            v-model="brief.include_brand_profile"
                            type="checkbox"
                            class="mt-1"
                        />
                        Include the workspace brand profile.
                    </label>
                    <label class="flex items-start gap-2 text-sm">
                        <input
                            v-model="brief.include_trends"
                            type="checkbox"
                            class="mt-1"
                        />
                        Include recent public Trend Desk sources when available.
                    </label>
                    <p
                        v-for="error in brief.errors"
                        :key="error"
                        class="text-sm text-destructive"
                        role="alert"
                    >
                        {{ error }}
                    </p>
                    <Button type="submit" :loading="brief.processing"
                        >Prepare context</Button
                    >
                </form>

                <aside
                    v-if="hasHistory"
                    class="space-y-3 rounded-xl border bg-card p-5"
                    aria-label="Recent sessions"
                >
                    <h2 class="text-lg font-semibold">Recent sessions</h2>
                    <ul class="divide-y">
                        <li v-for="entry in history" :key="entry.id">
                            <Link
                                :href="getHistoryUrl(entry.id)"
                                class="flex items-center justify-between gap-2 rounded-sm py-3 text-sm hover:underline"
                            >
                                <span
                                    >{{ formats[entry.format] }} ·
                                    {{ statuses[entry.status] }}<br /><span
                                        class="text-xs text-muted-foreground"
                                        >{{ dateLabel(entry.created_at) }}</span
                                    ></span
                                >
                                <IconArrowRight
                                    class="size-4"
                                    aria-hidden="true"
                                />
                            </Link>
                        </li>
                    </ul>
                </aside>
            </div>

            <section v-if="run" class="space-y-4 rounded-xl border bg-card p-5">
                <div>
                    <h2 class="text-lg font-semibold">Review the context</h2>
                    <p class="mt-1 text-sm text-muted-foreground">
                        {{ run.brief.scope }}
                    </p>
                    <p
                        v-if="run.brief.brand_profile"
                        class="mt-1 text-sm text-muted-foreground"
                    >
                        This brief includes the workspace brand profile.
                    </p>
                    <p class="mt-1 text-sm text-muted-foreground">
                        {{ run.brief.evidence.length }} evidence items ·
                        {{ run.brief.creator_memory.length }} measured
                        experiments ·
                        {{ run.brief.creator_feedback.length }} quality reviews
                    </p>
                </div>
                <p v-if="run.brief.visual_reference" class="text-sm">
                    This brief includes one image preview from your selected
                    post. A carousel cover or video thumbnail shows only that
                    frame.
                </p>
                <details class="rounded-md border px-3 py-2">
                    <summary class="cursor-pointer text-sm font-medium">
                        View the data sent to the hosted model
                    </summary>
                    <pre
                        class="mt-3 max-h-96 overflow-auto text-xs break-words whitespace-pre-wrap"
                        >{{ prettyBrief }}</pre
                    >
                </details>
                <form
                    v-if="isPrepared"
                    class="space-y-3"
                    @submit.prevent="sendBrief"
                >
                    <p v-if="run.expired" class="text-sm text-muted-foreground">
                        This context expired. Prepare a new brief to generate
                        directions.
                    </p>
                    <p
                        v-else-if="run.brand_profile_outdated"
                        class="text-sm text-muted-foreground"
                    >
                        The brand profile changed. Prepare a new brief to review
                        the current context.
                    </p>
                    <p
                        v-else-if="!run.can_generate"
                        class="text-sm text-muted-foreground"
                    >
                        Generation is unavailable for this brief. Prepare a
                        fresh brief after your provider is ready.
                    </p>
                    <label
                        v-else-if="!allowBrief"
                        class="flex items-start gap-2 text-sm"
                    >
                        <input
                            v-model="generation.consent"
                            type="checkbox"
                            class="mt-1"
                            required
                        />
                        <span v-if="run.provider === 'chatgpt-plan'">
                            Send the displayed brief to OpenAI using my ChatGPT
                            plan.
                        </span>
                        <span
                            v-else-if="
                                run.provider === 'ollama' || provider.local
                            "
                        >
                            Send the displayed brief to {{ run.model }} through
                            {{ run.provider }}. This runs locally via Ollama.
                        </span>
                        <span v-else>
                            Send the displayed brief to {{ run.model }} through
                            {{ run.provider }}. This uses API credits.
                        </span>
                    </label>
                    <p
                        v-for="error in generation.errors"
                        :key="error"
                        class="text-sm text-destructive"
                        role="alert"
                    >
                        {{ error }}
                    </p>
                    <Button
                        type="submit"
                        :disabled="!canSendBrief"
                        :loading="generation.processing"
                        >Generate three directions</Button
                    >
                </form>
                <p
                    v-if="isRunning"
                    class="text-sm text-muted-foreground"
                    role="status"
                >
                    Generating your three directions. You can come back from
                    Today when they’re ready.
                </p>
                <p
                    v-if="isFailed"
                    class="text-sm text-muted-foreground"
                    role="status"
                >
                    The model did not return a valid result. Prepare a new brief
                    to try again.
                </p>
            </section>

            <section
                v-if="run?.result"
                class="space-y-4"
                id="creative-directions"
                aria-label="Creative directions"
            >
                <div class="space-y-3 rounded-xl border bg-card p-5">
                    <h2 class="text-lg font-semibold">Choose a direction</h2>
                    <p class="text-sm">
                        The model suggests direction
                        {{ run.result.selected_id }}.
                        {{ run.result.selection_reason }}
                    </p>
                    <ul
                        v-if="filled(run.result.missing_data)"
                        class="list-disc ps-5 text-sm text-muted-foreground"
                    >
                        <li v-for="gap in run.result.missing_data" :key="gap">
                            {{ gap }}
                        </li>
                    </ul>
                    <label
                        v-if="hasChannels"
                        class="grid max-w-md gap-1.5 text-sm font-medium"
                    >
                        <span class="font-normal text-muted-foreground"
                            >Open a direction to edit it. For a carousel, choose
                            Slides in the composer. Approval starts tracking the
                            proposed window with a 10% lift target.</span
                        >
                        Draft channel
                        <select
                            v-model="creation.channel_id"
                            class="h-9 rounded-md border border-input bg-background px-2 text-sm"
                        >
                            <option value="" disabled>
                                Choose a connected channel
                            </option>
                            <option
                                v-for="channel in channelOptions"
                                :key="channel.id"
                                :value="channel.id"
                            >
                                {{ channel.label }} · {{ channel.platform }}
                            </option>
                        </select>
                    </label>
                    <p v-else class="text-sm text-muted-foreground">
                        Connect a channel to open a direction in the post
                        composer.
                    </p>
                    <p
                        v-for="error in creation.errors"
                        :key="error"
                        class="text-sm text-destructive"
                        role="alert"
                    >
                        {{ error }}
                    </p>
                </div>
                <div class="grid items-start gap-4 lg:grid-cols-3">
                    <article
                        v-for="candidate in run.result.candidates"
                        :key="candidate.id"
                        class="space-y-3 rounded-xl border bg-card p-5"
                    >
                        <h3 class="text-lg font-semibold">
                            {{ candidate.title }}
                        </h3>
                        <p class="font-medium">{{ candidate.hook }}</p>
                        <p class="text-sm text-muted-foreground">
                            {{ candidate.audience_value }}
                        </p>
                        <ol class="list-decimal space-y-1 ps-5 text-sm">
                            <li
                                v-for="(beat, position) in candidate.outline"
                                :key="position"
                            >
                                {{ beat }}
                            </li>
                        </ol>
                        <blockquote
                            class="rounded-md bg-muted px-3 py-2 text-sm whitespace-pre-wrap"
                        >
                            {{ candidate.publishable_text }}
                        </blockquote>
                        <p class="text-sm">{{ candidate.why_this_creator }}</p>
                        <p class="text-sm">{{ candidate.production_plan }}</p>
                        <details class="border-t pt-3 text-sm">
                            <summary class="cursor-pointer font-medium">
                                Experiment and evidence
                            </summary>
                            <div class="mt-3 space-y-2">
                                <p>{{ candidate.hypothesis }}</p>
                                <p>
                                    {{ candidate.experiment.change }}. Measure
                                    {{ candidate.experiment.primary_metric }}
                                    after
                                    {{ candidate.experiment.window_hours }}
                                    hours.
                                </p>
                                <p>{{ candidate.experiment.comparison }}</p>
                                <ul
                                    v-if="filled(candidate.evidence_ids)"
                                    class="list-disc space-y-1 ps-4"
                                >
                                    <li
                                        v-for="item in getEvidence(
                                            candidate.evidence_ids,
                                        )"
                                        :key="item.id"
                                    >
                                        <a
                                            v-if="item.url"
                                            :href="item.url"
                                            target="_blank"
                                            rel="noreferrer"
                                            class="underline"
                                            >{{ evidenceLabel(item) }}</a
                                        >
                                        <span v-else>{{
                                            evidenceLabel(item)
                                        }}</span>
                                    </li>
                                </ul>
                                <p v-else class="text-muted-foreground">
                                    This direction cites no source.
                                </p>
                                <ul
                                    class="list-disc space-y-1 ps-4 text-muted-foreground"
                                >
                                    <li
                                        v-for="(
                                            note, position
                                        ) in candidate.limitations"
                                        :key="position"
                                    >
                                        {{ note }}
                                    </li>
                                    <li
                                        v-for="(note, position) in candidate
                                            .experiment.confounders"
                                        :key="position"
                                    >
                                        {{ note }}
                                    </li>
                                </ul>
                            </div>
                        </details>
                        <div class="flex flex-wrap items-center gap-2">
                            <Button
                                v-if="getDraftUrl(candidate.id)"
                                as-child
                                variant="outline"
                            >
                                <Link :href="getDraftUrl(candidate.id)!"
                                    >Open draft</Link
                                >
                            </Button>
                            <Button
                                v-else
                                type="button"
                                variant="outline"
                                :disabled="!hasDraftChannel"
                                :loading="creating(candidate.id)"
                                @click="createDraft(candidate.id)"
                            >
                                Open in composer
                            </Button>
                            <select
                                v-model="visualVibe"
                                aria-label="Visual vibe"
                                class="h-9 rounded-md border border-input bg-background px-2 text-xs"
                                :disabled="generatingVisualCandidate !== null"
                            >
                                <option
                                    v-for="v in DESIGN_VIBES"
                                    :key="v.value"
                                    :value="v.value"
                                >
                                    {{ v.label }}
                                </option>
                            </select>
                            <Button
                                type="button"
                                :disabled="generatingVisualCandidate !== null"
                                :loading="generatingVisualCandidate === candidate.id"
                                @click="openCandidateWithVisuals(candidate)"
                            >
                                Visuals + Composer
                            </Button>
                        </div>
                        <p
                            v-if="visualError"
                            class="text-xs text-destructive"
                            role="alert"
                        >
                            {{ visualError }}
                        </p>
                        <BrainQualityReview
                            :key="getFeedbackKey(candidate.id)"
                            :run-id="run.id"
                            :candidate-id="candidate.id"
                            :saved="getFeedback(candidate.id)"
                        />
                    </article>
                </div>
            </section>
        </main>
    </AppLayout>
</template>
