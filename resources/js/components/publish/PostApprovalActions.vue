<script setup lang="ts">
import { router } from '@inertiajs/vue3';
import { IconCheck, IconX } from '@tabler/icons-vue';
import { trans } from 'laravel-vue-i18n';
import { computed, reactive, ref, shallowRef, useId } from 'vue';
import { toast } from 'vue-sonner';

import {
    approve,
    reject,
} from '@/actions/App/Http/Controllers/App/PostApprovalController';
import MediaLightbox from '@/components/media/MediaLightbox.vue';
import PostDetailsMedia from '@/components/publish/PostDetailsMedia.vue';
import PostPollResults from '@/components/publish/PostPollResults.vue';
import { Button } from '@/components/ui/button';
import { Checkbox } from '@/components/ui/checkbox';
import {
    Dialog,
    DialogContent,
    DialogDescription,
    DialogFooter,
    DialogHeader,
    DialogTitle,
} from '@/components/ui/dialog';
import { Textarea } from '@/components/ui/textarea';
import { getPlatformLabel } from '@/composables/usePlatformLogo';
import {
    POST_CARD_APPROVAL_RELOAD,
    schedulePostCard,
    toastFirstError,
    usePostCardReload,
} from '@/composables/usePostCardActions';
import { useWorkspaceAbilities } from '@/composables/useWorkspaceAbilities';
import { blank, filled } from '@/lib/helpers';
import { postPollResults } from '@/lib/poll';
import { postThreadOf } from '@/lib/postThread';
import {
    isBlankThreadReply,
    repliesAreComments,
    threadRepliesOf,
} from '@/lib/threadReplies';
import type { InstagramAudio } from '@/types/instagram';
import type { MediaItem } from '@/types/media';
import type { PostCard } from '@/types/publish';
import type { ThreadPost } from '@/types/thread-reply';

type ReviewDecision = 'approve' | 'reject';

type PublishingDetail = {
    key: string;
    labelKey?: string;
    label?: string;
    valueKey?: string;
    value?: string;
};

const checksToConfirm = ['evidence', 'voice', 'rights'] as const;
type ReviewCheck = (typeof checksToConfirm)[number];

const props = defineProps<{
    post: PostCard;
    testKey: string;
}>();

const { canApprove } = useWorkspaceAbilities();
const reload = usePostCardReload(POST_CARD_APPROVAL_RELOAD);
const reasonId = useId();
const review = shallowRef<{
    post: PostCard;
    revision: number;
    decision: ReviewDecision;
} | null>(null);
const checks = reactive<Record<ReviewCheck, boolean>>({
    evidence: false,
    voice: false,
    rights: false,
});
const reason = ref('');
const processing = ref(false);
const reverting = ref(false);
const lightbox = ref({ open: false, items: [] as MediaItem[], index: 0 });

const reviewPlatform = computed((): string | null => {
    const platform = review.value?.post.platform;

    if (!platform) {
        return null;
    }

    return getPlatformLabel(platform);
});
const reviewFormat = computed((): string | null => {
    const format = review.value?.post.content_type;

    if (!format) {
        return null;
    }

    return `posts.content_types.${format}.label`;
});
const isApproving = computed(() => review.value?.decision === 'approve');
const readyToSubmit = computed((): boolean => {
    if (!isApproving.value) {
        return !blank(reason.value);
    }

    return checksToConfirm.every((check) => checks[check]);
});
const reviewPosts = computed((): ThreadPost[] => {
    const target = review.value?.post;

    if (!target) {
        return [];
    }

    const thread = postThreadOf(target);

    if (thread.length) {
        return thread;
    }

    return [
        {
            text: target.content ?? '',
            media: target.media ?? [],
            poll: postPollResults(target).poll,
            pollTestSuffix: '',
        },
    ];
});

const audioSummary = (audio: unknown): string | null => {
    if (!audio || typeof audio !== 'object' || Array.isArray(audio)) {
        return null;
    }

    const record = audio as Partial<InstagramAudio>;
    const title =
        typeof record.title === 'string' && filled(record.title)
            ? record.title.trim()
            : null;
    const artist =
        typeof record.artist === 'string' && filled(record.artist)
            ? record.artist.trim()
            : null;
    const id =
        typeof record.id === 'string' && filled(record.id)
            ? record.id.trim()
            : null;

    if (title && artist) {
        return `${title} — ${artist}`;
    }

    return title ?? artist ?? id;
};

const trialGraduationKey = (value: unknown): string | null => {
    if (value === 'SS_PERFORMANCE') {
        return 'posts.form.instagram.trial_reel.auto';
    }

    if (value === 'MANUAL') {
        return 'posts.form.instagram.trial_reel.manual';
    }

    return null;
};

const publishingDetails = computed((): PublishingDetail[] => {
    const target = review.value?.post;

    if (!target) {
        return [];
    }

    const meta = target.meta ?? {};
    const replies = threadRepliesOf(meta).filter(
        (reply) => !isBlankThreadReply(reply),
    );
    const allMedia = [
        ...(target.media ?? []),
        ...replies.flatMap((reply) => reply.media ?? []),
    ];
    const details: PublishingDetail[] = [];

    const collaborators = Array.isArray(meta.collaborators)
        ? meta.collaborators
              .filter((handle): handle is string => typeof handle === 'string')
              .map((handle) => handle.trim().replace(/^@+/, ''))
              .filter((handle) => filled(handle))
              .map((handle) => `@${handle}`)
        : [];

    if (collaborators.length > 0) {
        details.push({
            key: 'collaborators',
            labelKey: 'posts.form.instagram.collaborators.label',
            value: collaborators.join(', '),
        });
    }

    const audio = audioSummary(meta.audio);

    if (audio) {
        details.push({
            key: 'audio',
            labelKey: 'posts.form.instagram.music.label',
            value: audio,
        });
    }

    const trialKey = trialGraduationKey(meta.trial_graduation);

    if (trialKey) {
        details.push({
            key: 'trial_graduation',
            labelKey: 'posts.form.instagram.trial_reel.label',
            valueKey: trialKey,
        });
    }

    if (meta.is_ai_generated === true) {
        details.push({
            key: 'is_ai_generated',
            labelKey: 'posts.form.ai_generated.label',
            valueKey: 'posts.approvals.review.yes',
        });
    }

    if (typeof meta.share_to_feed === 'boolean') {
        details.push({
            key: 'share_to_feed',
            labelKey: 'posts.form.instagram.share_to_feed',
            valueKey: meta.share_to_feed
                ? 'posts.approvals.review.yes'
                : 'posts.approvals.review.no',
        });
    }

    const userTags = Array.from(
        new Set(
            allMedia.flatMap((item) =>
                (item.meta?.user_tags ?? [])
                    .map((tag) =>
                        typeof tag?.username === 'string'
                            ? tag.username.trim().replace(/^@+/, '')
                            : '',
                    )
                    .filter((username) => filled(username))
                    .map((username) => `@${username}`),
            ),
        ),
    );

    if (userTags.length > 0) {
        details.push({
            key: 'user_tags',
            labelKey: 'posts.approvals.review.user_tags',
            value: userTags.join(', '),
        });
    }

    const altTexts = allMedia.flatMap((item, index) => {
        const alt =
            typeof item.meta?.alt_text === 'string'
                ? item.meta.alt_text.trim()
                : '';

        if (!filled(alt)) {
            return [];
        }

        return [allMedia.length > 1 ? `#${index + 1}: ${alt}` : alt];
    });

    if (altTexts.length > 0) {
        details.push({
            key: 'alt_text',
            labelKey: 'posts.approvals.review.alt_text',
            value: altTexts.join(' · '),
        });
    }

    if (replies.length > 0) {
        const isComment =
            filled(target.platform) && repliesAreComments(target.platform);
        const texts = replies
            .map((reply) =>
                typeof reply.text === 'string' ? reply.text.trim() : '',
            )
            .filter((text) => filled(text));
        const textSummary = texts.join(' / ');

        details.push({
            key: 'thread_replies',
            labelKey: isComment
                ? 'posts.approvals.review.first_comment'
                : 'posts.approvals.review.thread_replies',
            value: isComment
                ? textSummary || String(replies.length)
                : textSummary
                  ? `${replies.length} · ${textSummary}`
                  : String(replies.length),
        });
    }

    const handledMetaKeys = new Set([
        'collaborators',
        'audio',
        'trial_graduation',
        'is_ai_generated',
        'share_to_feed',
        'thread_replies',
        'channel_name',
        'poll',
        'source_url',
        'repurpose_id',
        'rss_feed_id',
        'rss_item_guid',
        'imported_from',
    ]);

    const formatMetaValue = (value: unknown): string | null => {
        if (value === null || value === undefined || value === '') {
            return null;
        }
        if (typeof value === 'boolean') {
            return value
                ? trans('posts.approvals.review.yes')
                : trans('posts.approvals.review.no');
        }
        if (typeof value === 'string' || typeof value === 'number') {
            return String(value);
        }
        if (Array.isArray(value)) {
            const primitives = value
                .map((entry) => formatMetaValue(entry))
                .filter((entry): entry is string => entry !== null);

            return primitives.length > 0 ? primitives.join(', ') : null;
        }
        if (typeof value === 'object') {
            return Object.keys(value as Record<string, unknown>).length > 0
                ? JSON.stringify(value)
                : null;
        }

        return null;
    };

    for (const [key, rawValue] of Object.entries(meta)) {
        if (handledMetaKeys.has(key)) {
            continue;
        }

        const formatted = formatMetaValue(rawValue);
        if (formatted === null) {
            continue;
        }

        details.push({
            key: `meta:${key}`,
            label: key
                .replace(/_/g, ' ')
                .replace(/\b\w/g, (char) => char.toUpperCase()),
            value: formatted,
        });
    }

    return details;
});

const startReview = (decision: ReviewDecision): void => {
    for (const check of checksToConfirm) {
        checks[check] = false;
    }

    reason.value = '';
    review.value = {
        post: props.post,
        revision: props.post.review_revision,
        decision,
    };
};

const closeReview = (): void => {
    lightbox.value.open = false;
    review.value = null;
};

const setReviewOpen = (open: boolean): void => {
    if (!open && !processing.value) {
        closeReview();
    }
};

const setCheck = (
    check: ReviewCheck,
    value: boolean | 'indeterminate',
): void => {
    checks[check] = value === true;
};

const openMedia = (items: MediaItem[], index: number): void => {
    lightbox.value = { open: true, items, index };
};

const successMessageKey = (decision: ReviewDecision): string => {
    if (decision === 'approve') {
        return 'posts.approvals.toasts.approved';
    }

    return 'posts.approvals.toasts.rejected';
};

const submitReview = (): void => {
    const current = review.value;

    if (!current || !readyToSubmit.value || processing.value) {
        return;
    }

    const options = {
        ...reload(),
        preserveScroll: true,
        onStart: () => {
            processing.value = true;
        },
        onFinish: () => {
            processing.value = false;
        },
        onSuccess: () => {
            closeReview();
            toast.success(trans(successMessageKey(current.decision)), {
                testId: 'post-approval-toast',
            });
        },
        onError: toastFirstError,
    };

    if (current.decision === 'approve') {
        router.put(
            approve.url(current.post.id),
            {
                review_revision: current.revision,
                checks: { ...checks },
            },
            options,
        );

        return;
    }

    router.put(
        reject.url(current.post.id),
        {
            review_revision: current.revision,
            reason: reason.value.trim(),
        },
        options,
    );
};

const revertRequest = (): void => {
    schedulePostCard(props.post.id, 'draft', {
        ...reload(),
        onStart: () => {
            reverting.value = true;
        },
        onFinish: () => {
            reverting.value = false;
        },
    });
};
</script>

<template>
    <div class="contents">
        <template v-if="canApprove">
            <Button
                variant="outline"
                :data-testid="`post-approve-${testKey}`"
                @click="startReview('approve')"
            >
                <IconCheck
                    class="-mx-0.5 size-4 text-success-text"
                    stroke-width="2.25"
                />
                {{ $t('posts.approvals.approve') }}
            </Button>
            <Button
                variant="outline"
                :data-testid="`post-reject-${testKey}`"
                @click="startReview('reject')"
            >
                <IconX
                    class="-mx-0.5 size-4 text-destructive-text"
                    stroke-width="2.25"
                />
                {{ $t('posts.approvals.reject') }}
            </Button>
        </template>
        <Button
            v-else
            variant="outline"
            :loading="reverting"
            :data-testid="`post-revert-${testKey}`"
            @click="revertRequest"
        >
            <IconX
                class="-mx-0.5 size-4 text-muted-foreground"
                stroke-width="2.25"
            />
            {{ $t('posts.approvals.revert') }}
        </Button>

        <Dialog v-if="review" :open="true" @update:open="setReviewOpen">
            <DialogContent :data-testid="`post-review-dialog-${testKey}`">
                <DialogHeader class="pe-8">
                    <DialogTitle v-if="isApproving">
                        {{ $t('posts.approvals.review.approve_title') }}
                    </DialogTitle>
                    <DialogTitle v-else>
                        {{ $t('posts.approvals.review.reject_title') }}
                    </DialogTitle>
                    <DialogDescription v-if="isApproving">
                        {{ $t('posts.approvals.review.approve_description') }}
                    </DialogDescription>
                    <DialogDescription v-else>
                        {{ $t('posts.approvals.review.reject_description') }}
                    </DialogDescription>
                </DialogHeader>

                <div
                    class="space-y-3 rounded-lg border border-border px-4 py-3"
                >
                    <div
                        class="flex flex-wrap items-center justify-between gap-2 text-xs text-muted-foreground"
                    >
                        <div
                            class="flex flex-wrap items-center gap-x-2 gap-y-1"
                        >
                            <span class="font-medium text-foreground">{{
                                review.post.social_account?.display_label
                            }}</span>
                            <span v-if="reviewPlatform">{{
                                reviewPlatform
                            }}</span>
                            <span v-if="reviewFormat">{{
                                $t(reviewFormat)
                            }}</span>
                        </div>
                        <span>{{
                            $t('posts.approvals.review.revision', {
                                revision: String(review.revision),
                            })
                        }}</span>
                    </div>
                    <div
                        v-for="(entry, index) in reviewPosts"
                        :key="index"
                        class="space-y-2"
                    >
                        <p
                            v-if="entry.text"
                            class="text-sm break-words whitespace-pre-wrap"
                        >
                            {{ entry.text }}
                        </p>
                        <PostDetailsMedia
                            v-if="entry.media.length"
                            :items="entry.media"
                            :bleed="false"
                            :test-key="`review-${testKey}-${index}`"
                            @open="openMedia(entry.media, $event)"
                        />
                        <PostPollResults
                            v-if="entry.poll"
                            :poll="entry.poll"
                            :test-id="`post-review-poll-${testKey}-${index}`"
                        />
                    </div>
                </div>

                <div
                    v-if="publishingDetails.length > 0"
                    class="space-y-2 rounded-lg border border-border px-4 py-3"
                    :data-testid="`post-review-details-${testKey}`"
                >
                    <p class="text-xs font-medium text-muted-foreground">
                        {{ $t('posts.approvals.review.publishing_details') }}
                    </p>
                    <dl class="space-y-1.5 text-xs">
                        <div
                            v-for="detail in publishingDetails"
                            :key="detail.key"
                            class="flex items-baseline justify-between gap-4"
                        >
                            <dt class="shrink-0 text-muted-foreground">
                                {{
                                    detail.labelKey
                                        ? $t(detail.labelKey)
                                        : detail.label
                                }}
                            </dt>
                            <dd
                                class="min-w-0 text-end break-words text-foreground"
                            >
                                {{
                                    detail.valueKey
                                        ? $t(detail.valueKey)
                                        : detail.value
                                }}
                            </dd>
                        </div>
                    </dl>
                </div>

                <div v-if="isApproving" class="space-y-3">
                    <label
                        v-for="check in checksToConfirm"
                        :key="check"
                        class="flex items-start gap-2 text-sm"
                    >
                        <Checkbox
                            class="mt-0.5"
                            :model-value="checks[check]"
                            :disabled="processing"
                            :data-testid="`post-review-check-${check}-${testKey}`"
                            @update:model-value="setCheck(check, $event)"
                        />
                        {{ $t(`posts.approvals.review.checks.${check}`) }}
                    </label>
                </div>
                <div v-else class="space-y-2">
                    <label :for="reasonId" class="text-sm font-medium">{{
                        $t('posts.approvals.review.reason')
                    }}</label>
                    <Textarea
                        :id="reasonId"
                        v-model="reason"
                        :disabled="processing"
                        maxlength="2000"
                        :data-testid="`post-review-reason-${testKey}`"
                    />
                </div>

                <DialogFooter>
                    <Button
                        variant="ghost"
                        :disabled="processing"
                        @click="closeReview"
                    >
                        {{ $t('common.cancel') }}
                    </Button>
                    <Button
                        v-if="isApproving"
                        :disabled="!readyToSubmit"
                        :loading="processing"
                        :data-testid="`post-approve-confirm-${testKey}`"
                        @click="submitReview"
                    >
                        {{ $t('posts.approvals.approve') }}
                    </Button>
                    <Button
                        v-else
                        variant="destructive"
                        :disabled="!readyToSubmit"
                        :loading="processing"
                        :data-testid="`post-reject-confirm-${testKey}`"
                        @click="submitReview"
                    >
                        {{ $t('posts.approvals.reject') }}
                    </Button>
                </DialogFooter>
                <MediaLightbox
                    v-model:open="lightbox.open"
                    :items="lightbox.items"
                    :start-index="lightbox.index"
                />
            </DialogContent>
        </Dialog>
    </div>
</template>
