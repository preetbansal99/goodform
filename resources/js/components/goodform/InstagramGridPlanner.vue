<script setup lang="ts">
export interface GridPostItem {
    id: string;
    content: string | null;
    status: string;
    scheduled_at: string | null;
    published_at: string | null;
}

defineProps<{
    posts: GridPostItem[];
}>();
</script>

<template>
    <div class="rounded-xl border border-neutral-200 bg-white p-4 shadow-sm dark:border-neutral-800 dark:bg-neutral-950">
        <div class="mb-3 flex items-center justify-between">
            <h3 class="text-sm font-semibold text-neutral-900 dark:text-neutral-100">
                Instagram Visual Grid Preview
            </h3>
            <span class="rounded-full bg-neutral-100 px-2 py-0.5 text-[11px] font-medium text-neutral-600 dark:bg-neutral-800 dark:text-neutral-300">
                3:4 Portrait Grid
            </span>
        </div>

        <div v-if="posts.length === 0" class="py-8 text-center text-xs text-neutral-500">
            No Instagram posts queued yet.
        </div>

        <div v-else class="grid grid-cols-3 gap-1.5">
            <div
                v-for="post in posts"
                :key="post.id"
                class="relative flex aspect-[3/4] flex-col justify-between overflow-hidden rounded-md border border-neutral-200 bg-neutral-50 p-2 dark:border-neutral-800 dark:bg-neutral-900"
            >
                <span class="self-start rounded bg-neutral-900/75 px-1.5 py-0.5 text-[10px] font-medium uppercase text-white">
                    {{ post.status }}
                </span>
                <p class="line-clamp-4 text-[11px] leading-tight text-neutral-800 dark:text-neutral-200">
                    {{ post.content || 'Media post' }}
                </p>
            </div>
        </div>
    </div>
</template>
