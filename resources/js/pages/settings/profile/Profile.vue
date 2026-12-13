<script setup lang="ts">
import { Form, Head, Link, router, useForm, usePage } from '@inertiajs/vue3';
import { computed, ref } from 'vue';

import ProfileController from '@/actions/App/Http/Controllers/App/Settings/ProfileController';
import type { PasswordRequirement } from '@/components/auth/PasswordRequirements.vue';
import DeleteUser from '@/components/DeleteUser.vue';
import PhotoUpload from '@/components/PhotoUpload.vue';
import type { ConnectedAccount } from '@/components/settings/profile/ProfileLoginSettings.vue';
import ProfileLoginSettings from '@/components/settings/profile/ProfileLoginSettings.vue';
import type { Session } from '@/components/settings/profile/ProfileSessions.vue';
import ProfileSessions from '@/components/settings/profile/ProfileSessions.vue';
import SettingsField from '@/components/settings/SettingsField.vue';
import SettingsSection from '@/components/settings/SettingsSection.vue';
import { Button } from '@/components/ui/button';
import { Input } from '@/components/ui/input';
import { Separator } from '@/components/ui/separator';
import { Switch } from '@/components/ui/switch';
import { Tabs, TabsContent, TabsList, TabsTrigger } from '@/components/ui/tabs';
import SettingsLayout from '@/layouts/SettingsLayout.vue';
import { deletePhoto, edit, uploadPhoto } from '@/routes/app/profile';
import { permissions } from '@/routes/goodform/brain/chatgpt';
import { send } from '@/routes/verification';

type ProfileTab = 'profile' | 'login' | 'sessions';

const PROFILE_TABS: ProfileTab[] = ['profile', 'login', 'sessions'];

interface Props {
    mustVerifyEmail: boolean;
    hasPassword: boolean;
    passwordRequirements: PasswordRequirement[];
    connectedAccounts: ConnectedAccount[];
    sessions: Session[];
}

defineProps<Props>();

const page = usePage();
const features = [
    [
        'writing',
        'Writing assistant',
        'Prompts, captions and previous suggestions from Home and the composer.',
    ],
    [
        'ideas',
        'Generate ideas',
        'Your answers and any brand profile or channel context you select, including post excerpts, metrics and audience notes.',
    ],
    [
        'brain',
        'Brain Studio',
        'The prepared brief, including the sources and workspace details shown in it.',
    ],
    [
        'agent',
        'Specialist agents',
        'Specialist goals and relevant public trends. When Generate ideas is on, agents also use brand, channel and learning context.',
    ],
] as const;
const access = useForm(
    page.props.chatGptPermissions ?? {
        writing: false,
        ideas: false,
        brain: false,
        agent: false,
    },
);
function toggleAccess(key: (typeof features)[number][0], value: boolean) {
    if (access.processing) return;
    access[key] = value;
    access.put(permissions.url(), {
        preserveScroll: true,
        onFinish: () => {
            if (page.props.chatGptPermissions)
                Object.assign(access, page.props.chatGptPermissions);
        },
    });
}
const user = computed(() => page.props.auth.user);

const profileTab = (value: unknown): ProfileTab =>
    PROFILE_TABS.find((tab) => tab === value) ?? 'profile';

const tab = ref<ProfileTab>(
    profileTab(
        new URL(page.url, window.location.origin).searchParams.get('tab'),
    ),
);

const selectTab = (value: string | number): void => {
    tab.value = profileTab(value);

    router.replace({
        url: edit({
            query: tab.value === 'profile' ? {} : { tab: tab.value },
        }).url,
        preserveScroll: true,
        preserveState: true,
    });
};
</script>

<template>
    <Head :title="$t('settings.profile.title')" />

    <SettingsLayout :title="$t('settings.profile.title')">
        <Tabs
            :model-value="tab"
            class="flex flex-col gap-8"
            @update:model-value="selectTab"
        >
            <TabsList variant="line">
                <TabsTrigger
                    v-for="value in PROFILE_TABS"
                    :key="value"
                    :value="value"
                    :data-testid="`profile-tab-${value}`"
                >
                    {{ $t(`settings.profile.tabs.${value}`) }}
                </TabsTrigger>
            </TabsList>

            <TabsContent value="profile" class="flex flex-col gap-10">
                <SettingsSection
                    :title="$t('settings.profile.photo_heading')"
                    :description="$t('settings.profile.photo_description')"
                >
                    <PhotoUpload
                        :photo-url="user.photo_url"
                        :has-photo="user.has_photo"
                        :name="user.name"
                        :upload-url="uploadPhoto().url"
                        :delete-url="deletePhoto().url"
                        size="sm"
                    />
                </SettingsSection>

                <Separator />

                <SettingsSection
                    :title="$t('settings.profile.heading')"
                    :description="$t('settings.profile.description')"
                >
                    <Form
                        v-bind="ProfileController.update.form()"
                        class="flex flex-col gap-6"
                        v-slot="{ errors, processing }"
                    >
                        <SettingsField
                            :label="$t('settings.profile.name')"
                            for="name"
                            :error="errors.name"
                        >
                            <Input
                                id="name"
                                name="name"
                                :default-value="user.name"
                                autocomplete="name"
                                :placeholder="
                                    $t('settings.profile.name_placeholder')
                                "
                            />
                        </SettingsField>

                        <SettingsField
                            :label="$t('settings.profile.email')"
                            for="email"
                            :error="errors.email"
                        >
                            <Input
                                id="email"
                                type="email"
                                name="email"
                                :default-value="user.email"
                                autocomplete="username"
                                :placeholder="
                                    $t('settings.profile.email_placeholder')
                                "
                            />
                        </SettingsField>

                        <div
                            v-if="mustVerifyEmail && !user.email_verified_at"
                            class="-mt-4 flex flex-col gap-2"
                        >
                            <p class="text-sm text-muted-foreground">
                                {{ $t('settings.profile.email_unverified') }}
                                <Link
                                    :href="send()"
                                    as="button"
                                    class="cursor-pointer text-primary-text underline underline-offset-4 transition-control hover:text-primary-text-hover"
                                >
                                    {{
                                        $t(
                                            'settings.profile.resend_verification',
                                        )
                                    }}
                                </Link>
                            </p>
                        </div>

                        <Button
                            :disabled="processing"
                            class="self-start"
                            data-test="update-profile-button"
                        >
                            {{ $t('settings.profile.save') }}
                        </Button>
                    </Form>
                </SettingsSection>

                <Separator />

                <template v-if="page.props.chatGptPermissions">
                    <SettingsSection
                        title="ChatGPT permissions"
                        description="For this workspace, send the items below to ChatGPT when you run each tool. Turn a switch off to ask each time. Publishing still requires your approval."
                    >
                        <div class="divide-y">
                            <label
                                v-for="[key, title, description] in features"
                                :key="key"
                                class="flex cursor-pointer items-center justify-between gap-5 py-4"
                            >
                                <span class="min-w-0 text-sm"
                                    ><span class="font-medium">{{ title }}</span
                                    ><span
                                        class="mt-1 block text-muted-foreground"
                                        >{{ description }}</span
                                    ></span
                                >
                                <Switch
                                    :aria-label="title"
                                    :model-value="access[key]"
                                    :disabled="access.processing"
                                    @update:model-value="
                                        toggleAccess(key, $event)
                                    "
                                />
                            </label>
                        </div>
                        <p
                            role="status"
                            class="min-h-5 text-xs text-muted-foreground"
                        >
                            {{
                                access.processing
                                    ? 'Saving…'
                                    : access.hasErrors
                                      ? 'Could not save. Try again.'
                                      : access.recentlySuccessful
                                        ? 'Saved'
                                        : ''
                            }}
                        </p>
                    </SettingsSection>
                    <Separator />
                </template>
                <DeleteUser :has-password="hasPassword" />
            </TabsContent>

            <TabsContent value="login">
                <ProfileLoginSettings
                    :has-password="hasPassword"
                    :password-requirements="passwordRequirements"
                    :connected-accounts="connectedAccounts"
                />
            </TabsContent>

            <TabsContent value="sessions">
                <ProfileSessions :sessions="sessions" />
            </TabsContent>
        </Tabs>
    </SettingsLayout>
</template>
