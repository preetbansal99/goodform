<script setup lang="ts">
import { router, useHttp } from '@inertiajs/vue3';
import { computed, onBeforeUnmount, onMounted, ref, watch } from 'vue';

import { Button } from '@/components/ui/button';
import { show, store } from '@/routes/goodform/instagram/history';
import type { InstagramHistoryStatus } from '@/types/goodform-instagram-sync';

const props = defineProps<{
    channelId: string;
    sync: InstagramHistoryStatus;
}>();
const current = ref(props.sync);
const refresh = useHttp<{ manual: boolean }, InstagramHistoryStatus>({
    manual: false,
});
const read = useHttp<Record<string, never>, InstagramHistoryStatus>({});
const requestError = ref('');
let timer: ReturnType<typeof setTimeout> | undefined;
let alive = false;
let lastRequest = 0;
const busyStates = ['queued', 'running', 'waiting'];
const pending = computed(() => busyStates.includes(current.value.status));
const labels: Record<string, string> = {
    queued: 'Instagram check queued.',
    running: 'Collecting Instagram history.',
    due: 'An Instagram check is due.',
    waiting: 'Instagram sync is waiting to retry.',
    failed: 'Instagram history sync failed.',
    permission: 'Reconnect Instagram with permission to read post history.',
    fresh: 'Latest feed check completed.',
};
const syncErrors: Record<string, string> = {
    authentication:
        'Instagram rejected the saved login. Reconnect this account to resume sync.',
    permission:
        'Instagram denied the history request. Review this account’s permissions.',
    rate_limited: 'Instagram asked Goodform to wait before checking again.',
    transient: 'Instagram is temporarily unavailable. Goodform will retry.',
    queue_failed:
        'The collector stopped before finishing. Request another check.',
};
const syncError = computed(() => {
    if (current.value.error) {
        return syncErrors[current.value.error];
    }
    return '';
});
const storyErrors: Record<string, string> = {
    permission:
        'Instagram denied access to Stories. Check the permissions on your connection.',
    malformed:
        'Instagram returned an unreadable Story response. Try checking again.',
    partial:
        'Instagram returned an incomplete Story list. Some items may be missing.',
};
const statusText = computed(() => labels[current.value.status]);
const storyError = computed(() => {
    if (current.value.story_error) {
        return storyErrors[current.value.story_error];
    }
    return '';
});
const checkedAt = computed(() => {
    if (current.value.last_checked_at) {
        return new Date(current.value.last_checked_at).toLocaleString();
    }
    return 'No successful Story check recorded yet';
});
const requestInProgress = computed(() => refresh.processing || read.processing);
const remember = (next: InstagramHistoryStatus): void => {
    const before = current.value;
    current.value = next;
    if (
        before.last_checked_at !== next.last_checked_at ||
        (busyStates.includes(before.status) &&
            !busyStates.includes(next.status))
    ) {
        router.reload({ only: ['instagram', 'report', 'highlights'] });
    }
};
const scheduleRead = (): void => {
    clearTimeout(timer);
    if (!alive || document.hidden) {
        return;
    }
    let delay = 300000;
    if (pending.value) {
        delay = 5000;
    }
    if (current.value.status === 'waiting') {
        delay = 60000;
    }
    timer = setTimeout(poll, delay);
};
const poll = async (): Promise<void> => {
    if (!alive || document.hidden || requestInProgress.value) {
        return;
    }
    try {
        const result = await read.get(show.url(props.channelId));
        if (alive) {
            requestError.value = '';
            remember(result);
            if (result.status === 'due') {
                void requestCheck(false);
            }
        }
    } catch {
        if (alive) {
            requestError.value =
                'Could not read the sync status. Check again when Goodform is available.';
        }
    } finally {
        scheduleRead();
    }
};
const requestCheck = async (manual: boolean): Promise<void> => {
    if (!alive || document.hidden || requestInProgress.value) {
        return;
    }
    if (!manual && Date.now() - lastRequest < 15000) {
        scheduleRead();
        return;
    }
    clearTimeout(timer);
    lastRequest = Date.now();
    refresh.manual = manual;
    try {
        const result = await refresh.post(store.url(props.channelId));
        if (alive) {
            requestError.value = '';
            remember(result);
        }
    } catch {
        if (alive) {
            requestError.value =
                'Could not request an Instagram check. Try again.';
        }
    } finally {
        scheduleRead();
    }
};
const onWake = (): void => {
    if (document.hidden) {
        clearTimeout(timer);
        return;
    }
    void requestCheck(false);
};
const checkNow = (): void => {
    void requestCheck(true);
};
watch(
    () => props.sync,
    (value) => {
        current.value = value;
        scheduleRead();
    },
);
onMounted(() => {
    alive = true;
    document.addEventListener('visibilitychange', onWake);
    window.addEventListener('focus', onWake);
    onWake();
});
onBeforeUnmount(() => {
    alive = false;
    clearTimeout(timer);
    refresh.cancel();
    read.cancel();
    document.removeEventListener('visibilitychange', onWake);
    window.removeEventListener('focus', onWake);
});
</script>

<template>
    <div class="flex flex-wrap items-center gap-3 text-sm">
        <div role="status" class="text-start sm:text-end">
            <p v-if="current.status !== 'fresh'">{{ statusText }}</p>
            <p v-if="syncError" class="text-xs text-muted-foreground">
                {{ syncError }}
            </p>
            <p class="text-xs text-muted-foreground">
                {{ current.last_checked_at ? 'Stories checked ' : ''
                }}{{ checkedAt }}
            </p>
            <p
                v-if="storyError"
                class="text-xs text-amber-700 dark:text-amber-300"
            >
                {{ storyError }}
            </p>
            <p v-if="requestError" class="text-xs text-destructive">
                {{ requestError }}
            </p>
        </div>
        <Button
            type="button"
            variant="outline"
            size="sm"
            :loading="refresh.processing"
            :disabled="pending"
            @click="checkNow"
        >
            Refresh Instagram
        </Button>
    </div>
</template>
