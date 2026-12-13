<script setup lang="ts">
import ChatHistoryNav from '@/components/goodform/ChatHistoryNav.vue';
import { Dialog, DialogContent, DialogTitle } from '@/components/ui/dialog';
import {
    DropdownMenu,
    DropdownMenuContent,
    DropdownMenuLabel,
    DropdownMenuRadioGroup,
    DropdownMenuRadioItem,
    DropdownMenuTrigger,
} from '@/components/ui/dropdown-menu';
import { Sheet, SheetContent, SheetTitle } from '@/components/ui/sheet';
import { jsonHeaders } from '@/composables/useAgentNative';
import { openPostComposer } from '@/composables/useGlobalPostComposer';
import {
    DESIGN_VIBES,
    VISUAL_SOURCE_LABEL,
    visualToPngFile,
    type DesignVibe,
    type GeneratedVisual,
    type GeneratedVisualsResponse,
} from '@/lib/aiVisuals';
import { index as schedule } from '@/routes/app/posts';
import { edit as settings } from '@/routes/app/profile';
import { index as brain } from '@/routes/goodform/brain';
import { models as catalog, index, send, undo } from '@/routes/goodform/chat';
import { Head } from '@inertiajs/vue3';
import {
    IconArrowUp,
    IconArrowUpRight,
    IconBrandInstagram,
    IconCheck,
    IconChevronDown,
    IconChevronLeft,
    IconChevronRight,
    IconCopy,
    IconHistory,
    IconLayoutSidebar,
    IconLayoutSidebarLeftCollapse,
    IconPencilPlus,
    IconLoader2,
    IconPhoto,
    IconRotate2,
} from '@tabler/icons-vue';
import { useClipboard } from '@vueuse/core';
import { computed, nextTick, onMounted, reactive, ref, watch } from 'vue';

type Slide = { number: number; url: string; text: string | null };
type Turn = {
    request_id: string;
    user: string;
    assistant: string;
    assistant_html: string;
    model: string;
    change: string | null;
    slides: string[];
    undo?: object | null;
};
const props = defineProps<{
    recent: { id: string; title: string }[];
    thread: { id: string; title: string; turns: Turn[] } | null;
    draft: string | null;
    previews: Slide[];
    readOnly: boolean;
    chatChannels: { id: string; name: string }[];
}>();
const chatId = props.thread?.id ?? crypto.randomUUID();
const turns = ref<Turn[]>(props.thread?.turns ?? []);
const post = ref(props.draft);
const previews = ref(props.previews);
const channel = ref(props.chatChannels[0]?.id ?? '');
const message = ref('');
const models = ref<string[]>([]);
const model = ref(turns.value.at(-1)?.model ?? '');
const busy = ref(false);
const pending = ref('');
const error = ref('');
const setupError = ref(false);
const historyOpen = ref(false);
const tail = ref<HTMLElement>();
const input = ref<HTMLTextAreaElement>();
const empty = computed(() => !turns.value.length && !pending.value);
const collapsed = ref(false);
const previewIndex = ref(0);
const previewOpen = ref(false);
const preview = computed(() => previews.value[previewIndex.value]);
const chats = computed(() =>
    turns.value.length
        ? [
              { id: chatId, title: props.thread?.title || turns.value[0].user },
              ...props.recent.filter((chat) => chat.id !== chatId),
          ]
        : props.recent,
);
const {
    copy,
    copied,
    text: copiedText,
    isSupported: canCopy,
} = useClipboard({ legacy: true });
const starters = computed(() =>
    post.value
        ? [
              {
                  label: 'Edit a slide',
                  prompt: 'Make slide two more conversational.',
              },
              {
                  label: 'Refine the caption',
                  prompt: 'Suggest two shorter captions for this draft.',
              },
          ]
        : [
              {
                  label: 'Make a carousel',
                  prompt: 'Make a carousel for my next Instagram post.',
              },
              {
                  label: 'Explore recent posts',
                  prompt: 'What have we posted recently, and what should we try next?',
              },
          ],
);
watch(message, async () => {
    await nextTick();
    if (input.value) {
        input.value.style.height = 'auto';
        input.value.style.height =
            Math.min(input.value.scrollHeight, 160) + 'px';
    }
});
function pickStarter(prompt: string) {
    message.value = prompt;
    input.value?.focus();
}
function openSlide(i: number) {
    previewIndex.value = i;
    previewOpen.value = true;
}
let retryId = '';
let retryKey = '';
async function scrollDown() {
    await nextTick();
    tail.value?.scrollIntoView({ block: 'nearest' });
}
async function loadModels() {
    error.value = '';
    setupError.value = false;
    try {
        const response = await fetch(catalog.url(), { headers: jsonHeaders() });
        const data = await response.json();
        if (!response.ok) throw Error(data.message || 'Could not load models.');
        models.value = data.models;
        if (!models.value.includes(model.value)) model.value = data.default;
    } catch (e) {
        error.value =
            e instanceof Error ? e.message : 'Could not load ChatGPT models.';
        setupError.value = true;
    }
}
onMounted(() => {
    if (!props.readOnly) void loadModels();
    void scrollDown();
});
async function submit() {
    const text = message.value.trim();
    if (!text || busy.value || !model.value || setupError.value) return;
    const key = JSON.stringify([
        turns.value.length,
        text,
        model.value,
        channel.value,
    ]);
    if (key !== retryKey) {
        retryId = crypto.randomUUID();
        retryKey = key;
    }
    busy.value = true;
    pending.value = text;
    message.value = '';
    error.value = '';
    void scrollDown();
    try {
        const res = await fetch(send.url(), {
            method: 'POST',
            headers: jsonHeaders(),
            body: JSON.stringify({
                chat_id: chatId,
                request_id: retryId,
                turn_count: turns.value.length,
                post_id: post.value,
                channel_id: channel.value || null,
                message: text,
                model: model.value,
            }),
        });
        const data = await res.json();
        if (!res.ok)
            throw Error(data.message || 'Could not complete the request.');
        turns.value = data.turns;
        previews.value = data.previews;
        post.value = data.post_id;
        window.history.replaceState(
            window.history.state,
            '',
            index.url({ query: { chat: chatId } }),
        );
    } catch (e) {
        message.value = text;
        error.value =
            e instanceof Error ? e.message : 'Could not send your message.';
    } finally {
        busy.value = false;
        pending.value = '';
        await scrollDown();
        input.value?.focus();
    }
}
async function undoEdit(turn: Turn) {
    if (busy.value) return;
    busy.value = true;
    error.value = '';
    try {
        const response = await fetch(undo.url(chatId), {
            method: 'POST',
            headers: jsonHeaders(),
            body: JSON.stringify({ request_id: turn.request_id }),
        });
        const data = await response.json();
        if (!response.ok)
            throw Error(data.message || 'Could not undo the edit.');
        turns.value = data.turns;
        previews.value = data.previews;
    } catch (e) {
        error.value =
            e instanceof Error ? e.message : 'Could not undo the edit.';
    } finally {
        busy.value = false;
    }
}
type TurnVisualState = {
    vibe: DesignVibe;
    loading: boolean;
    converting: boolean;
    error: string;
    images: GeneratedVisual[];
    selectedIds: string[];
};

const turnVisuals = reactive<Record<string, TurnVisualState>>({});

function getTurnVisualState(requestId: string): TurnVisualState {
    if (!turnVisuals[requestId]) {
        turnVisuals[requestId] = {
            vibe: 'editorial',
            loading: false,
            converting: false,
            error: '',
            images: [],
            selectedIds: [],
        };
    }
    return turnVisuals[requestId];
}

async function generateTurnVisuals(turn: Turn): Promise<void> {
    const state = getTurnVisualState(turn.request_id);
    if (state.loading || !turn.assistant.trim()) return;
    state.loading = true;
    state.error = '';
    try {
        const response = await fetch('/posts/ai/visuals', {
            method: 'POST',
            headers: jsonHeaders(),
            body: JSON.stringify({
                caption: turn.assistant,
                prompt: turn.user,
                vibe: state.vibe,
                aspect_ratio: '4:5',
                count: 3,
                chatgpt_consent: true,
            }),
        });
        const data = (await response.json()) as Partial<GeneratedVisualsResponse> & {
            message?: string;
        };
        if (!response.ok || !Array.isArray(data.images)) {
            throw Error(data.message || 'Could not generate visuals right now.');
        }
        state.images = data.images;
        state.selectedIds = data.images.map((item) => item.id);
    } catch (e) {
        state.error =
            e instanceof Error ? e.message : 'Could not generate visuals right now.';
    } finally {
        state.loading = false;
    }
}

function toggleTurnVisual(requestId: string, visualId: string): void {
    const state = getTurnVisualState(requestId);
    if (state.selectedIds.includes(visualId)) {
        state.selectedIds = state.selectedIds.filter((id) => id !== visualId);
    } else {
        state.selectedIds = [...state.selectedIds, visualId];
    }
}

async function openTurnInComposerWithImages(turn: Turn): Promise<void> {
    const state = getTurnVisualState(turn.request_id);
    const selected = state.images.filter((item) =>
        state.selectedIds.includes(item.id),
    );
    if (!selected.length || state.converting) return;
    state.converting = true;
    state.error = '';
    try {
        const files = await Promise.all(
            selected.map((item, idx) => visualToPngFile(item, idx)),
        );
        openPostComposer({
            socialAccountIds: channel.value ? [channel.value] : [],
            draft: {
                content: turn.assistant,
                media: [],
                scheduled_at: null,
                label_ids: [],
                files,
            },
        });
    } catch (e) {
        state.error =
            e instanceof Error
                ? e.message
                : 'Could not prepare images for composer.';
    } finally {
        state.converting = false;
    }
}

function keydown(event: KeyboardEvent) {
    if (event.key === 'Enter' && !event.shiftKey && !event.isComposing) {
        event.preventDefault();
        void submit();
    }
}
</script>
<template>
    <Head title="Chat" />
    <div
        class="chat-shell flex h-dvh overflow-hidden bg-background text-foreground"
    >
        <aside
            v-if="!collapsed"
            class="hidden w-64 shrink-0 border-e border-foreground/[.06] bg-foreground/[.035] md:block"
        >
            <ChatHistoryNav :chats="chats" :active="chatId" />
        </aside>
        <Sheet v-model:open="historyOpen"
            ><SheetContent side="left" class="w-72 max-w-[85vw] gap-0 p-0"
                ><SheetTitle class="sr-only">Chat history</SheetTitle
                ><ChatHistoryNav
                    :chats="chats"
                    :active="chatId" /></SheetContent
        ></Sheet>
        <div class="relative flex min-w-0 flex-1 flex-col">
            <header class="flex h-16 shrink-0 items-center gap-1 px-3 sm:px-5">
                <button
                    type="button"
                    class="icon-button md:hidden"
                    aria-label="Chat history"
                    @click="historyOpen = true"
                >
                    <IconLayoutSidebar />
                </button>
                <button
                    type="button"
                    class="icon-button hidden md:inline-flex"
                    :aria-label="
                        collapsed
                            ? 'Show chat history'
                            : 'Collapse chat history'
                    "
                    :title="
                        collapsed
                            ? 'Show chat history'
                            : 'Collapse chat history'
                    "
                    @click="collapsed = !collapsed"
                >
                    <component
                        :is="
                            collapsed
                                ? IconLayoutSidebar
                                : IconLayoutSidebarLeftCollapse
                        "
                    />
                </button>
                <DropdownMenu
                    ><DropdownMenuTrigger as-child
                        ><button
                            type="button"
                            aria-label="Choose ChatGPT model"
                            :disabled="busy || !models.length || readOnly"
                            class="flex min-w-0 items-center gap-2 rounded-xl px-2.5 py-2 hover:bg-muted"
                        >
                            <span
                                class="flex min-w-0 flex-col items-start leading-tight sm:flex-row sm:items-center sm:gap-2"
                            >
                                <span class="font-semibold tracking-tight"
                                    >Goodform</span
                                >
                                <span
                                    v-if="model"
                                    class="truncate text-xs text-muted-foreground sm:text-sm"
                                    >{{ model }}</span
                                > </span
                            ><IconChevronDown
                                class="size-4 shrink-0 text-muted-foreground"
                            /></button
                    ></DropdownMenuTrigger>
                    <DropdownMenuContent
                        align="start"
                        class="min-w-52 rounded-xl p-1.5"
                        ><DropdownMenuLabel>ChatGPT model</DropdownMenuLabel
                        ><DropdownMenuRadioGroup v-model="model"
                            ><DropdownMenuRadioItem
                                v-for="m in models"
                                :key="m"
                                :value="m"
                                >{{ m }}</DropdownMenuRadioItem
                            ></DropdownMenuRadioGroup
                        ></DropdownMenuContent
                    ></DropdownMenu
                >
                <a
                    v-if="post && !readOnly"
                    :href="schedule.url({ query: { edit: post } })"
                    class="ms-auto inline-flex shrink-0 items-center gap-1 rounded-full border px-3 py-1.5 text-sm hover:bg-muted"
                    >Open draft<IconArrowUpRight class="size-4"
                /></a>
                <a
                    v-else
                    :href="index.url()"
                    aria-label="New chat"
                    title="New chat"
                    class="icon-button ms-auto md:hidden"
                    ><IconPencilPlus
                /></a>
            </header>
            <main
                aria-label="Conversation"
                class="relative flex min-h-0 flex-1 flex-col"
                :class="empty ? 'overflow-y-auto' : ''"
            >
                <div
                    v-if="!empty"
                    class="min-h-0 flex-1 overflow-y-auto overscroll-contain"
                    aria-label="Messages"
                >
                    <div
                        class="chat-column space-y-9 pt-4 pb-5 sm:pt-8"
                        aria-live="polite"
                    >
                        <article
                            v-for="turn in turns"
                            :key="turn.request_id"
                            class="space-y-6"
                        >
                            <p class="user-message">{{ turn.user }}</p>
                            <div class="space-y-2">
                                <div
                                    class="flex items-center gap-2 text-xs font-medium text-muted-foreground"
                                >
                                    <img
                                        src="/favicon.svg"
                                        alt=""
                                        class="size-5"
                                    />Goodform <span aria-hidden="true">·</span>
                                    {{ turn.model }}
                                </div>
                                <div
                                    v-if="turn.assistant_html"
                                    class="chat-answer"
                                    v-html="turn.assistant_html"
                                />
                                <p
                                    v-else
                                    class="chat-answer whitespace-pre-wrap"
                                >
                                    {{ turn.assistant }}
                                </p>
                                <details
                                    v-if="turn.change"
                                    class="group w-fit max-w-full rounded-lg bg-muted/65 px-3 py-2 text-sm"
                                >
                                    <summary
                                        class="flex cursor-pointer list-none items-center gap-2"
                                    >
                                        <IconCheck class="size-4" />{{
                                            turn.change
                                        }}<IconChevronDown
                                            class="size-3.5 opacity-60 group-open:rotate-180"
                                        />
                                    </summary>
                                    <ol
                                        v-if="turn.slides.length"
                                        class="mt-3 space-y-2 border-t pt-3"
                                    >
                                        <li
                                            v-for="(slide, i) in turn.slides"
                                            :key="i"
                                            class="break-words whitespace-pre-wrap"
                                        >
                                            {{
                                                turn.slides.length > 1
                                                    ? i + 1 + '. '
                                                    : ''
                                            }}{{ slide }}
                                        </li>
                                    </ol>
                                    <a
                                        v-if="post && !readOnly"
                                        :href="
                                            schedule.url({
                                                query: { edit: post },
                                            })
                                        "
                                        class="mt-2 inline-flex items-center gap-1 underline"
                                        >Open draft<IconArrowUpRight
                                            class="size-3"
                                    /></a>
                                </details>
                                <div class="flex items-center gap-1">
                                    <button
                                        v-if="canCopy"
                                        type="button"
                                        class="icon-button small"
                                        :aria-label="
                                            copied &&
                                            copiedText === turn.assistant
                                                ? 'Copied'
                                                : 'Copy response'
                                        "
                                        title="Copy response"
                                        @click="copy(turn.assistant)"
                                    >
                                        <component
                                            :is="
                                                copied &&
                                                copiedText === turn.assistant
                                                    ? IconCheck
                                                    : IconCopy
                                            "
                                        />
                                    </button>
                                    <button
                                        v-if="
                                            !readOnly &&
                                            turn.undo &&
                                            turns.at(-1)?.request_id ===
                                                turn.request_id
                                        "
                                        :disabled="busy"
                                        class="flex items-center gap-1.5 rounded px-2 py-1 text-xs text-muted-foreground hover:bg-muted"
                                        @click="undoEdit(turn)"
                                    >
                                        <IconRotate2 class="size-4" />Undo edit
                                    </button>
                                    <div
                                        v-if="!readOnly && turn.assistant.trim()"
                                        class="ms-1 inline-flex items-center gap-1 rounded-md border border-border/70 bg-muted/40 p-0.5"
                                    >
                                        <select
                                            v-model="getTurnVisualState(turn.request_id).vibe"
                                            :disabled="getTurnVisualState(turn.request_id).loading"
                                            aria-label="Design vibe"
                                            class="h-6 rounded bg-transparent px-1.5 text-xs text-foreground outline-none"
                                        >
                                            <option
                                                v-for="v in DESIGN_VIBES"
                                                :key="v.value"
                                                :value="v.value"
                                            >
                                                {{ v.label }}
                                            </option>
                                        </select>
                                        <button
                                            type="button"
                                            :disabled="getTurnVisualState(turn.request_id).loading"
                                            class="inline-flex h-6 items-center gap-1 rounded bg-background px-2 text-xs font-medium hover:bg-muted disabled:opacity-50"
                                            @click="generateTurnVisuals(turn)"
                                        >
                                            <IconLoader2
                                                v-if="getTurnVisualState(turn.request_id).loading"
                                                class="size-3.5 animate-spin"
                                            />
                                            <IconPhoto v-else class="size-3.5" />
                                            {{ getTurnVisualState(turn.request_id).images.length ? 'Regenerate' : 'Visuals' }}
                                        </button>
                                    </div>
                                </div>
                                <div
                                    v-if="
                                        getTurnVisualState(turn.request_id).error ||
                                        getTurnVisualState(turn.request_id).images.length
                                    "
                                    class="mt-2 rounded-xl border border-border/70 bg-muted/25 p-3"
                                >
                                    <p
                                        v-if="getTurnVisualState(turn.request_id).error"
                                        class="mb-2 text-xs text-destructive"
                                    >
                                        {{ getTurnVisualState(turn.request_id).error }}
                                    </p>
                                    <template v-if="getTurnVisualState(turn.request_id).images.length">
                                        <div class="grid grid-cols-3 gap-2">
                                            <button
                                                v-for="img in getTurnVisualState(turn.request_id).images"
                                                :key="img.id"
                                                type="button"
                                                class="group relative overflow-hidden rounded-lg border text-left transition"
                                                :class="
                                                    getTurnVisualState(turn.request_id).selectedIds.includes(img.id)
                                                        ? 'border-foreground ring-2 ring-foreground/20'
                                                        : 'border-border opacity-60 hover:opacity-100'
                                                "
                                                @click="toggleTurnVisual(turn.request_id, img.id)"
                                            >
                                                <img
                                                    :src="img.image_data_uri"
                                                    :alt="img.title"
                                                    class="aspect-[4/5] w-full bg-muted object-cover"
                                                />
                                                <span
                                                    class="absolute top-1.5 right-1.5 rounded-full bg-background/90 px-1.5 py-0.5 text-[10px] font-medium"
                                                >
                                                    {{ VISUAL_SOURCE_LABEL[img.image_source] }}
                                                </span>
                                                <div class="truncate bg-background/95 px-2 py-1 text-[11px] font-medium">
                                                    {{ img.title }}
                                                </div>
                                            </button>
                                        </div>
                                        <div class="mt-2.5 flex items-center justify-between gap-2">
                                            <span class="text-xs text-muted-foreground">
                                                {{ getTurnVisualState(turn.request_id).selectedIds.length }} /
                                                {{ getTurnVisualState(turn.request_id).images.length }} selected
                                            </span>
                                            <button
                                                type="button"
                                                :disabled="
                                                    !getTurnVisualState(turn.request_id).selectedIds.length ||
                                                    getTurnVisualState(turn.request_id).converting
                                                "
                                                class="inline-flex items-center gap-1.5 rounded-full bg-foreground px-3 py-1.5 text-xs font-medium text-background transition-opacity disabled:opacity-40"
                                                @click="openTurnInComposerWithImages(turn)"
                                            >
                                                {{ getTurnVisualState(turn.request_id).converting ? 'Preparing…' : 'Open in composer with images' }}
                                            </button>
                                        </div>
                                    </template>
                                </div>
                            </div>
                        </article>
                        <div v-if="pending" class="space-y-6">
                            <p class="user-message">{{ pending }}</p>
                            <p
                                role="status"
                                class="flex items-center gap-2 text-sm text-muted-foreground"
                            >
                                <span
                                    class="size-2 rounded-full bg-current motion-safe:animate-pulse"
                                />Working on your request…
                            </p>
                        </div>
                        <section
                            v-if="previews.length"
                            aria-label="Current draft slides"
                            class="rounded-2xl border p-3 sm:p-4"
                        >
                            <h2
                                class="mb-3 flex items-center gap-2 text-sm font-medium"
                            >
                                <IconPhoto class="size-4" />Current draft<span
                                    class="text-xs font-normal text-muted-foreground"
                                    >· {{ previews.length }}
                                    {{
                                        previews.length === 1
                                            ? 'slide'
                                            : 'slides'
                                    }}</span
                                >
                            </h2>
                            <div class="flex gap-2 overflow-x-auto pb-1">
                                <button
                                    v-for="(slide, i) in previews"
                                    :key="slide.number"
                                    type="button"
                                    class="w-28 shrink-0 rounded-lg text-start sm:w-32"
                                    :aria-label="
                                        'Preview slide ' + slide.number
                                    "
                                    @click="openSlide(i)"
                                >
                                    <img
                                        :src="slide.url"
                                        :alt="
                                            slide.text ||
                                            'Slide ' + slide.number
                                        "
                                        class="aspect-[4/5] w-full rounded-lg bg-muted object-contain"
                                    />
                                </button>
                            </div>
                        </section>
                        <div ref="tail" />
                    </div>
                </div>
                <div v-else class="flex-1" />
                <div
                    class="chat-column shrink-0"
                    :class="empty ? 'py-5' : 'pt-2 pb-4 sm:pb-6'"
                >
                    <div v-if="empty" class="mb-6 text-center">
                        <img
                            src="/favicon.svg"
                            alt=""
                            class="mx-auto mb-4 size-10"
                        />
                        <h1
                            class="text-[clamp(1.65rem,3.7vw,2.35rem)] font-semibold tracking-[-.045em]"
                        >
                            {{
                                post
                                    ? 'What would you change?'
                                    : 'What are we making today?'
                            }}
                        </h1>
                        <button
                            v-if="previews.length"
                            class="mt-2 text-sm text-muted-foreground underline"
                            @click="openSlide(0)"
                        >
                            Preview {{ previews.length }} draft slides
                        </button>
                    </div>
                    <p
                        v-if="readOnly"
                        class="rounded-xl bg-muted p-4 text-center text-sm"
                    >
                        This post has left drafts. You can still read its
                        conversation.
                    </p>
                    <template v-else>
                        <div
                            v-if="error"
                            role="alert"
                            class="mb-2 rounded-xl border px-3 py-2 text-sm"
                        >
                            {{ error }}
                            <template v-if="setupError"
                                ><a :href="settings.url()" class="underline"
                                    >Settings</a
                                >
                                ·
                                <a :href="brain.url()" class="underline"
                                    >Connect ChatGPT</a
                                >
                                ·
                                <button class="underline" @click="loadModels">
                                    Retry
                                </button></template
                            >
                        </div>
                        <form
                            class="rounded-[26px] border border-foreground/15 bg-card px-3 pt-3 pb-2.5 shadow-[0_3px_16px_rgba(0,0,0,.06)] focus-within:border-foreground/30 sm:px-4"
                            @submit.prevent="submit"
                        >
                            <textarea
                                ref="input"
                                v-model="message"
                                aria-label="Message Goodform"
                                :placeholder="
                                    post
                                        ? 'Ask about this draft…'
                                        : 'Message Goodform…'
                                "
                                maxlength="6000"
                                rows="1"
                                :disabled="busy"
                                class="block max-h-40 min-h-8 w-full resize-none bg-transparent px-1.5 py-1 text-base leading-6 outline-none"
                                @keydown="keydown"
                            />
                            <div class="mt-1 flex items-center gap-2">
                                <label
                                    v-if="!post && chatChannels.length"
                                    class="relative flex max-w-[75%] items-center gap-1.5 rounded-full px-2 py-1.5 text-xs text-muted-foreground hover:bg-muted"
                                    ><IconBrandInstagram class="size-4" /><span
                                        class="truncate"
                                        >{{
                                            chatChannels.find(
                                                (c) => c.id === channel,
                                            )?.name
                                        }}</span
                                    ><IconChevronDown class="size-3" /><select
                                        v-model="channel"
                                        aria-label="Draft channel"
                                        :disabled="busy"
                                        class="absolute inset-0 w-full cursor-pointer opacity-0"
                                    >
                                        <option
                                            v-for="c in chatChannels"
                                            :key="c.id"
                                            :value="c.id"
                                        >
                                            {{ c.name }}
                                        </option>
                                    </select></label
                                >
                                <span
                                    v-else-if="post"
                                    class="flex items-center gap-1.5 px-2 text-xs text-muted-foreground"
                                    ><IconPhoto class="size-4" />Current
                                    draft</span
                                >
                                <button
                                    type="submit"
                                    aria-label="Send message"
                                    :disabled="
                                        busy ||
                                        !message.trim() ||
                                        !models.length
                                    "
                                    class="ms-auto grid size-9 place-items-center rounded-full bg-foreground text-background transition-opacity disabled:opacity-30"
                                >
                                    <IconArrowUp class="size-5" />
                                </button>
                            </div>
                        </form>
                        <div
                            v-if="empty"
                            class="mt-4 flex flex-wrap justify-center gap-2"
                        >
                            <button
                                v-for="(starter, i) in starters"
                                :key="starter.label"
                                class="inline-flex items-center gap-1.5 rounded-full border px-3 py-2 text-xs text-muted-foreground hover:bg-muted sm:text-sm"
                                @click="pickStarter(starter.prompt)"
                            >
                                <component
                                    :is="i === 0 ? IconPencilPlus : IconHistory"
                                    class="size-4"
                                />{{ starter.label }}
                            </button>
                        </div>
                    </template>
                </div>
                <div v-if="empty" class="flex-[1.25]" />
            </main>
        </div>
    </div>
    <Dialog v-model:open="previewOpen"
        ><DialogContent
            class="max-h-[96dvh] w-[min(95vw,34rem)] gap-3 p-4 sm:p-5"
            ><DialogTitle class="text-base"
                >Slide {{ preview?.number }} of
                {{ previews.length }}</DialogTitle
            ><img
                v-if="preview"
                :src="preview.url"
                :alt="preview.text || 'Slide ' + preview.number"
                class="mx-auto max-h-[69dvh] max-w-full rounded-lg object-contain" />
            <div class="flex justify-between">
                <button
                    type="button"
                    aria-label="Previous slide"
                    class="icon-button"
                    :disabled="previewIndex === 0"
                    @click="previewIndex--"
                >
                    <IconChevronLeft /></button
                ><button
                    type="button"
                    aria-label="Next slide"
                    class="icon-button"
                    :disabled="previewIndex >= previews.length - 1"
                    @click="previewIndex++"
                >
                    <IconChevronRight />
                </button></div></DialogContent
    ></Dialog>
</template>
<style scoped>
.chat-column {
    width: min(100% - 2rem, 46rem);
    margin-inline: auto;
}
.chat-answer {
    font-size: 0.98rem;
    line-height: 1.72;
    overflow-wrap: anywhere;
}
.chat-answer :deep(> * + *) {
    margin-top: 0.75em;
}
.chat-answer :deep(ul),
.chat-answer :deep(ol) {
    padding-inline-start: 1.5em;
}
.chat-answer :deep(ul) {
    list-style: disc;
}
.chat-answer :deep(ol) {
    list-style: decimal;
}
.chat-answer :deep(li + li) {
    margin-top: 0.25em;
}
.chat-answer :deep(:is(h1, h2, h3, h4, h5, h6)) {
    font-size: 1.05em;
    font-weight: 650;
}
.chat-answer :deep(a) {
    text-decoration: underline;
    text-underline-offset: 0.16em;
}
.chat-answer :deep(blockquote) {
    border-inline-start: 3px solid var(--border);
    padding-inline-start: 1em;
}
.chat-answer :deep(code) {
    background: var(--muted);
    border-radius: 0.25rem;
    padding: 0.12em 0.25em;
    font-size: 0.9em;
}
.chat-answer :deep(pre) {
    overflow-x: auto;
    border-radius: 0.75rem;
    background: var(--muted);
    padding: 1em;
}
.user-message {
    margin-inline-start: auto;
    width: fit-content;
    max-width: 85%;
    border-radius: 1.35rem;
    background: var(--muted);
    padding: 0.7rem 1.1rem;
    white-space: pre-wrap;
    overflow-wrap: anywhere;
    font-size: 0.965rem;
    line-height: 1.6;
}
.icon-button {
    align-items: center;
    justify-content: center;
    min-width: 2.35rem;
    min-height: 2.35rem;
    border-radius: 0.65rem;
    color: var(--muted-foreground);
}
.icon-button:not(.hidden) {
    display: inline-flex;
}
.icon-button:disabled {
    opacity: 0.35;
}
.icon-button:hover:not(:disabled) {
    background: var(--muted);
    color: var(--foreground);
}
.icon-button svg {
    width: 1.15rem;
    height: 1.15rem;
}
.icon-button.small {
    min-width: 1.9rem;
    min-height: 1.9rem;
}
.icon-button.small svg {
    width: 0.95rem;
    height: 0.95rem;
}
.chat-shell :is(a, button, select):focus-visible {
    outline: 2px solid var(--ring);
    outline-offset: 2px;
}
@media (min-width: 768px) {
    .icon-button.md\:hidden {
        display: none;
    }
}
</style>
