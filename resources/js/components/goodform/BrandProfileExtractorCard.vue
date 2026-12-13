<script setup lang="ts">
import { ref } from 'vue';

interface ExtractedBrandKit {
    brand_name: string;
    tagline: string;
    colors: string[];
    fonts: string[];
    voice_rules: string[];
    pillars: string[];
}

interface ExtractResult {
    source: string;
    fetched_live: boolean;
    brand_markdown: string;
    brand_kit: ExtractedBrandKit;
    applied: boolean;
}

import { jsonHeaders } from '@/composables/useAgentNative';
import { brand } from '@/routes/goodform/tools';

const emit = defineEmits<{
    (e: 'extracted', payload: ExtractResult): void;
}>();

const target = ref('');
const loading = ref(false);
const error = ref<string | null>(null);
const result = ref<ExtractResult | null>(null);

async function extract(apply = false): Promise<void> {
    const value = target.value.trim();
    if (!value) {
        error.value = 'Enter a public website URL or @handle.';
        return;
    }

    loading.value = true;
    error.value = null;

    const isHandle =
        value.startsWith('@') || (!value.includes('.') && !value.includes('/'));
    const body = isHandle ? { handle: value, apply } : { url: value, apply };

    try {
        const res = await fetch(brand.url(), {
            method: 'POST',
            headers: jsonHeaders(),
            body: JSON.stringify(body),
        });
        const json = await res.json();
        if (!res.ok) {
            throw new Error(json?.message ?? 'Brand extraction failed.');
        }
        result.value = json.data as ExtractResult;
        emit('extracted', result.value);
    } catch (err) {
        error.value = err instanceof Error ? err.message : 'Unexpected error.';
    } finally {
        loading.value = false;
    }
}
</script>

<template>
    <div
        class="rounded-xl border border-neutral-200 bg-white p-4 shadow-sm dark:border-neutral-800 dark:bg-neutral-950"
    >
        <div class="mb-3">
            <h3
                class="text-sm font-semibold text-neutral-900 dark:text-neutral-100"
            >
                Brand profile
            </h3>
            <p class="text-xs text-neutral-500">
                Preview a website or start a template from a handle. Apply
                replaces your saved brand profile.
            </p>
        </div>

        <div class="flex gap-2">
            <input
                v-model="target"
                type="text"
                placeholder="https://yourbrand.com or @handle"
                class="w-full rounded-lg border border-neutral-300 px-3 py-1.5 text-sm dark:border-neutral-700 dark:bg-neutral-900"
            />
            <button
                type="button"
                :disabled="loading"
                class="rounded-lg bg-neutral-900 px-3 py-1.5 text-xs font-medium text-white disabled:opacity-50 dark:bg-white dark:text-neutral-900"
                @click="extract(false)"
            >
                {{ loading ? 'Scanning...' : 'Preview' }}
            </button>
            <button
                type="button"
                :disabled="loading"
                class="rounded-lg bg-blue-600 px-3 py-1.5 text-xs font-medium text-white disabled:opacity-50"
                @click="extract(true)"
            >
                Apply
            </button>
        </div>

        <p v-if="error" class="mt-2 text-xs text-red-600">{{ error }}</p>

        <div
            v-if="result"
            class="mt-4 space-y-2 border-t border-neutral-200 pt-3 dark:border-neutral-800"
        >
            <div class="flex items-center justify-between text-xs">
                <span
                    class="font-medium text-neutral-900 dark:text-neutral-100"
                >
                    {{ result.brand_kit.brand_name }}
                </span>
                <span class="text-neutral-500">
                    {{
                        result.applied
                            ? 'Saved to Brand Profile'
                            : 'Preview Ready'
                    }}
                </span>
            </div>
            <div class="flex flex-wrap gap-1.5">
                <span
                    v-for="hex in result.brand_kit.colors"
                    :key="hex"
                    class="inline-flex items-center gap-1 rounded-full border border-neutral-200 px-2 py-0.5 text-[11px]"
                >
                    <span
                        class="h-2.5 w-2.5 rounded-full"
                        :style="{ backgroundColor: hex }"
                    />
                    {{ hex }}
                </span>
            </div>
        </div>
    </div>
</template>
