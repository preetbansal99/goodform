<script setup lang="ts">
import { Link, useHttp } from '@inertiajs/vue3';
import { computed, ref } from 'vue';

import InputError from '@/components/InputError.vue';
import { Button } from '@/components/ui/button';
import { Input } from '@/components/ui/input';
import ConnectLayout from '@/layouts/ConnectLayout.vue';
import { DOCS_URL } from '@/lib/docs';
import { filled } from '@/lib/helpers';
import { copyToClipboard } from '@/lib/utils';
import { channels } from '@/routes/app/workspace';
import { update, updateUnified } from '@/routes/goodform/instagram-setup';

const props = defineProps<{
    workspaceId: string;
    configured: boolean;
    redirectUrl: string;
    connectUrl: string;
    unifiedConfigured: boolean;
    unifiedRedirectUrl: string;
    unifiedConnectUrl: string;
}>();

const method = ref<'unified' | 'legacy'>(
    props.configured && !props.unifiedConfigured ? 'legacy' : 'unified',
);
const form = useHttp({ client_id: '', client_secret: '', config_id: '' });
const configuredMethods = ref({
    unified: props.unifiedConfigured,
    legacy: props.configured,
});
const failed = ref(false);
const copied = ref(false);
const isUnified = computed(() => method.value === 'unified');
const currentMethodConfigured = computed(
    () => configuredMethods.value[method.value],
);
const currentRedirectUrl = computed(() =>
    isUnified.value ? props.unifiedRedirectUrl : props.redirectUrl,
);
const currentConnectUrl = computed(() =>
    isUnified.value ? props.unifiedConnectUrl : props.connectUrl,
);
const ready = computed(
    () =>
        filled(form.client_id) &&
        filled(form.client_secret) &&
        (!isUnified.value || filled(form.config_id)),
);
const guideUrl = `${DOCS_URL}#instagram-setup`;

const selectMethod = (next: 'unified' | 'legacy'): void => {
    method.value = next;
    form.client_id = '';
    form.client_secret = '';
    form.config_id = '';
    form.clearErrors();
    failed.value = false;
    copied.value = false;
};

const save = async (): Promise<void> => {
    if (!ready.value || form.processing) {
        return;
    }

    failed.value = false;
    form.clearErrors();
    try {
        const updateRoute = isUnified.value ? updateUnified : update;
        await form.put(updateRoute.url(props.workspaceId), {
            onSuccess: () => {
                form.client_id = '';
                form.client_secret = '';
                form.config_id = '';
                configuredMethods.value[method.value] = true;
            },
        });
    } catch {
        failed.value = true;
    } finally {
        form.client_secret = '';
    }
};

const copyAddress = async (): Promise<void> => {
    copied.value = await copyToClipboard(currentRedirectUrl.value, undefined, {
        showSuccessToast: false,
    });
};
</script>

<template>
    <ConnectLayout
        :title="$t('accounts.instagram_setup.title')"
        platform="instagram"
        :close-url="channels.url()"
    >
        <div class="space-y-2">
            <h1 class="font-heading text-2xl font-semibold">
                {{ $t('accounts.instagram_setup.title') }}
            </h1>
        </div>

        <div
            class="flex flex-wrap gap-2"
            role="group"
            aria-label="Instagram login method"
        >
            <Button
                type="button"
                :variant="isUnified ? 'default' : 'outline'"
                :aria-pressed="isUnified"
                :disabled="form.processing"
                @click="selectMethod('unified')"
            >
                Unified Login
            </Button>
            <Button
                type="button"
                :variant="isUnified ? 'outline' : 'default'"
                :aria-pressed="!isUnified"
                :disabled="form.processing"
                @click="selectMethod('legacy')"
            >
                Existing Instagram Login
            </Button>
        </div>

        <div class="space-y-2 rounded-lg border bg-muted/50 p-3 text-sm">
            <p v-if="isUnified" class="text-muted-foreground">
                In
                <a
                    href="https://developers.facebook.com/apps/"
                    target="_blank"
                    rel="noopener noreferrer"
                    class="underline"
                    >Meta App Dashboard</a
                >, open
                <strong
                    >API setup with Unified login → Configure your app</strong
                >. Select your configuration and register the address below
                under <strong>Redirect URL</strong>. Copy its
                <strong>Configuration ID</strong>, then get the
                <strong>App ID</strong> and <strong>App Secret</strong> from
                <strong>App settings → Basic</strong>.
            </p>
            <p v-else class="text-muted-foreground">
                {{ $t('accounts.instagram_setup.description') }}
                Use this option if your existing Meta app shows
                <strong>API setup with Instagram login</strong>.
            </p>
            <a :href="guideUrl" class="inline-block underline">{{
                $t('accounts.connect.actions.view_setup')
            }}</a>
        </div>

        <div class="space-y-2 rounded-lg border p-3">
            <p class="text-sm font-medium">
                {{ $t('accounts.instagram_setup.redirect_url') }}
            </p>
            <div class="flex flex-wrap items-center gap-2">
                <code
                    class="min-w-0 flex-1 text-xs break-all text-muted-foreground select-all"
                    dir="ltr"
                    >{{ currentRedirectUrl }}</code
                >
                <Button
                    type="button"
                    variant="outline"
                    size="sm"
                    @click="copyAddress"
                >
                    <template v-if="copied">{{ $t('mcp.copied') }}</template>
                    <template v-else>{{ $t('mcp.copy') }}</template>
                </Button>
            </div>
        </div>

        <form class="space-y-4" autocomplete="off" @submit.prevent="save">
            <div class="space-y-1.5">
                <label for="instagram-client-id" class="text-sm font-medium">{{
                    isUnified ? 'Meta App ID' : 'Instagram App ID'
                }}</label>
                <Input
                    id="instagram-client-id"
                    v-model="form.client_id"
                    inputmode="numeric"
                    maxlength="64"
                    autocomplete="off"
                    :aria-invalid="Boolean(form.errors.client_id)"
                    :disabled="form.processing"
                    required
                />
                <InputError :message="form.errors.client_id" />
            </div>
            <div class="space-y-1.5">
                <label
                    for="instagram-client-secret"
                    class="text-sm font-medium"
                    >{{
                        isUnified ? 'Meta App Secret' : 'Instagram App Secret'
                    }}</label
                >
                <Input
                    id="instagram-client-secret"
                    v-model="form.client_secret"
                    type="password"
                    maxlength="255"
                    autocomplete="off"
                    :aria-invalid="Boolean(form.errors.client_secret)"
                    :disabled="form.processing"
                    required
                />
                <InputError :message="form.errors.client_secret" />
            </div>
            <div v-if="isUnified" class="space-y-1.5">
                <label for="instagram-config-id" class="text-sm font-medium"
                    >Configuration ID</label
                >
                <Input
                    id="instagram-config-id"
                    v-model="form.config_id"
                    inputmode="numeric"
                    maxlength="64"
                    autocomplete="off"
                    :aria-invalid="Boolean(form.errors.config_id)"
                    :disabled="form.processing"
                    required
                />
                <InputError :message="form.errors.config_id" />
            </div>

            <p v-if="failed" class="text-sm text-destructive" role="alert">
                {{ $t('accounts.instagram_setup.save_failed') }}
            </p>

            <div class="flex flex-wrap items-center justify-end gap-2">
                <Button as-child variant="outline">
                    <Link :href="channels.url()">{{
                        $t('accounts.connect.actions.back')
                    }}</Link>
                </Button>
                <Button
                    type="submit"
                    :disabled="!ready"
                    :loading="form.processing"
                >
                    {{ $t('settings.profile.save') }}
                </Button>
            </div>
        </form>

        <div
            v-if="currentMethodConfigured"
            class="flex flex-wrap items-center justify-between gap-3 rounded-lg border p-3"
        >
            <p class="text-sm" role="status">
                {{ $t('accounts.instagram_setup.saved') }}
            </p>
            <Button as-child>
                <a :href="currentConnectUrl">{{
                    $t('accounts.instagram_connect.connect')
                }}</a>
            </Button>
        </div>
    </ConnectLayout>
</template>
