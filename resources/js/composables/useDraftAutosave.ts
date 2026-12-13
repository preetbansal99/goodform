import { onBeforeUnmount, ref, watch, type Ref } from 'vue';

export interface DraftAutosaveOptions {
    storageKey: string;
    delayMs?: number;
    onPersist?: (value: string) => Promise<void> | void;
}

export function useDraftAutosave(draft: Ref<string>, options: DraftAutosaveOptions) {
    const delayMs = options.delayMs ?? 600;
    const status = ref<'idle' | 'saving' | 'saved' | 'error'>('idle');
    const lastSavedAt = ref<string | null>(null);
    let timer: ReturnType<typeof setTimeout> | null = null;

    if (typeof window !== 'undefined' && draft.value === '') {
        const cached = window.localStorage.getItem(options.storageKey);
        if (cached) {
            draft.value = cached;
        }
    }

    async function flush(): Promise<void> {
        status.value = 'saving';
        try {
            if (typeof window !== 'undefined') {
                window.localStorage.setItem(options.storageKey, draft.value);
            }
            if (options.onPersist) {
                await options.onPersist(draft.value);
            }
            status.value = 'saved';
            lastSavedAt.value = new Date().toISOString();
        } catch {
            status.value = 'error';
        }
    }

    function clear(): void {
        if (typeof window !== 'undefined') {
            window.localStorage.removeItem(options.storageKey);
        }
        status.value = 'idle';
    }

    watch(draft, () => {
        if (timer !== null) {
            clearTimeout(timer);
        }
        status.value = 'saving';
        timer = setTimeout(() => {
            void flush();
        }, delayMs);
    });

    onBeforeUnmount(() => {
        if (timer !== null) {
            clearTimeout(timer);
        }
    });

    return {
        status,
        lastSavedAt,
        flush,
        clear,
    };
}
