<script setup lang="ts">
import AppLogo from '@/components/AppLogo.vue';
import { goodform } from '@/routes/app';
import { index } from '@/routes/goodform/chat';
import {
    IconArrowLeft,
    IconMessage,
    IconPencilPlus,
    IconSearch,
} from '@tabler/icons-vue';
import { computed, ref } from 'vue';

const props = defineProps<{
    chats: { id: string; title: string }[];
    active: string;
}>();
const search = ref('');
const filtered = computed(() =>
    props.chats.filter((chat) =>
        chat.title.toLowerCase().includes(search.value.trim().toLowerCase()),
    ),
);
</script>
<template>
    <nav
        aria-label="Chat navigation"
        class="flex h-full min-h-0 flex-col px-3 py-5"
    >
        <a
            :href="goodform.url()"
            aria-label="Goodform workspace"
            class="mb-7 w-fit px-3 text-xl"
            ><AppLogo
        /></a>
        <a
            :href="index.url()"
            class="flex items-center gap-3 rounded-xl border bg-background px-3 py-2.5 text-sm font-medium shadow-sm hover:bg-muted"
            ><IconPencilPlus class="size-[18px]" />New chat</a
        >
        <label
            class="mt-2 flex items-center gap-3 rounded-xl px-3 py-2.5 text-muted-foreground focus-within:bg-background focus-within:ring-1 focus-within:ring-ring"
            ><IconSearch class="size-[18px] shrink-0" /><input
                v-model="search"
                type="search"
                aria-label="Search chats"
                placeholder="Search chats"
                class="min-w-0 flex-1 bg-transparent text-sm text-foreground outline-none"
        /></label>
        <h2 class="mx-3 mt-8 mb-2 text-xs font-medium text-muted-foreground">
            Recent chats
        </h2>
        <div class="min-h-0 flex-1 overflow-y-auto">
            <a
                v-for="chat in filtered"
                :key="chat.id"
                :aria-current="chat.id === active ? 'page' : undefined"
                :href="index.url({ query: { chat: chat.id } })"
                :title="chat.title"
                class="flex items-center gap-2.5 rounded-lg px-3 py-2.5 text-sm hover:bg-foreground/5"
                :class="{
                    'bg-foreground/[.07] font-medium': chat.id === active,
                }"
                ><IconMessage
                    class="size-4 shrink-0 text-muted-foreground"
                /><span class="truncate">{{ chat.title }}</span></a
            >
            <p
                v-if="!filtered.length"
                class="px-3 py-2 text-sm text-muted-foreground"
            >
                {{
                    search
                        ? 'No matching chats.'
                        : 'Your chats will appear here.'
                }}
            </p>
        </div>
        <a
            :href="goodform.url()"
            class="mt-3 flex items-center gap-3 border-t px-3 pt-4 text-sm hover:underline"
            ><IconArrowLeft class="size-4" />Back to Today</a
        >
    </nav>
</template>
