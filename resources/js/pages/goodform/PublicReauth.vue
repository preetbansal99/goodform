<script setup lang="ts">
import { Head } from '@inertiajs/vue3';

defineProps<{
    reauth: {
        platform: string;
        username: string | null;
        expires_at: string;
        token: string;
    } | null;
    error: string | null;
}>();
</script>

<template>
    <Head title="Reconnect Social Account" />
    <main class="mx-auto flex min-h-screen max-w-lg flex-col justify-center px-4 py-12">
        <div class="rounded-2xl border bg-white p-6 text-center shadow-sm dark:border-neutral-800 dark:bg-neutral-950">
            <h1 class="text-xl font-semibold">One-Click Channel Reconnect</h1>

            <p v-if="error || !reauth" class="mt-4 rounded-lg bg-red-50 p-3 text-sm text-red-700">
                {{ error || 'Reconnect link unavailable.' }}
            </p>

            <template v-else>
                <p class="mt-3 text-sm text-neutral-600 dark:text-neutral-300">
                    Refresh the OAuth connection for
                    <strong class="uppercase">{{ reauth.platform }}</strong>
                    <span v-if="reauth.username"> (@{{ reauth.username }})</span>
                    without logging into the workspace dashboard.
                </p>
                <a
                    :href="`/api/v1/goodform/oauth-reauth/${reauth.token}`"
                    class="mt-6 inline-flex rounded-lg bg-neutral-900 px-5 py-2.5 text-sm font-medium text-white dark:bg-white dark:text-neutral-900"
                >
                    Verify &amp; Continue to OAuth
                </a>
                <p class="mt-3 text-xs text-neutral-500">Link expires {{ reauth.expires_at }}</p>
            </template>
        </div>
    </main>
</template>
