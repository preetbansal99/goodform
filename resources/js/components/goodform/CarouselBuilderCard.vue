<script setup lang="ts">
import { jsonHeaders } from '@/composables/useAgentNative';
import { openPostComposer } from '@/composables/useGlobalPostComposer';
import { carousel, outline } from '@/routes/goodform/tools';
import type { SidebarChannel } from '@/types/channel';
import { usePage } from '@inertiajs/vue3';
import { onMounted, ref, watchEffect } from 'vue';

const props = defineProps<{
    caption?: string;
    postId?: string | null;
    embedded?: boolean;
}>();
const emit = defineEmits<{ attach: [files: File[]] }>();
const page = usePage();
const lines = (props.caption ?? '')
    .split(/\n+/)
    .map((l) => l.trim())
    .filter(Boolean);
const topic = ref(lines[0]?.slice(0, 200) ?? '');
const points = ref(lines.slice(1, 9).join('\n'));
const closing = ref('What would you add?');
const ratio = ref('4:5');
const slides = ref<string[]>([]);
const colors = ref({ bg: '#202420', fg: '#fbf5e6', accent: '#eca477' });
const index = ref(0);
const busy = ref(false);
const error = ref('');
const preview = ref<HTMLCanvasElement>();
const channel = ref(
    (page.props.channels as SidebarChannel[] | undefined)?.find((c) =>
        c.platform.startsWith('instagram'),
    )?.id,
);
onMounted(async () => {
    if (!props.postId) return;
    busy.value = true;
    try {
        const res = await fetch(outline.url(props.postId), {
            headers: jsonHeaders(),
        });
        if (!res.ok) throw new Error();
        const data = await res.json();
        if (data.title) {
            topic.value = data.title;
            points.value = data.points.join('\n');
        }
    } catch {
        error.value =
            'Could not load the saved outline. You can still enter slide text.';
    } finally {
        busy.value = false;
    }
});
async function build() {
    busy.value = true;
    error.value = '';
    try {
        const items = points.value
            .split('\n')
            .map((s) => s.trim())
            .filter(Boolean);
        if (!items.length || items.length > 8)
            throw new Error('Enter one to eight lines, one per slide.');
        const res = await fetch(carousel.url(), {
            method: 'POST',
            headers: jsonHeaders(),
            body: JSON.stringify({
                topic: topic.value,
                points: items,
                cta: closing.value,
                aspect_ratio: ratio.value,
            }),
        });
        const data = await res.json();
        if (!res.ok) throw new Error(data.message);
        colors.value = data.data.theme;
        slides.value = data.data.slides.map(
            (s: { kind: string; headline: string; body: string }) =>
                s.kind === 'cover' ? s.headline : s.body,
        );
        index.value = 0;
    } catch (e) {
        error.value =
            e instanceof Error ? e.message : 'Could not build slides.';
    } finally {
        busy.value = false;
    }
}
function paint(canvas: HTMLCanvasElement, i: number) {
    canvas.width = 1080;
    canvas.height = ratio.value === '4:5' ? 1350 : 1080;
    const ctx = canvas.getContext('2d')!;
    const { fg, bg, accent } = colors.value;
    ctx.fillStyle = bg;
    ctx.fillRect(0, 0, 1080, canvas.height);
    ctx.fillStyle = accent;
    ctx.fillRect(76, 82, (928 * (i + 1)) / slides.value.length, 10);
    ctx.fillStyle = fg;
    ctx.font = '500 34px system-ui';
    ctx.fillText(
        String(i + 1).padStart(2, '0') +
            '   /   ' +
            String(slides.value.length).padStart(2, '0'),
        76,
        166,
    );
    const words = slides.value[i].trim().split(/\s+/);
    for (let size = i === 0 ? 100 : 76; size >= 28; size -= 2) {
        ctx.font =
            i === 0
                ? 'bold ' + size + 'px Georgia'
                : '600 ' + size + 'px system-ui';
        const rows: string[] = [];
        let row = '';
        for (const word of words) {
            const next = (row + ' ' + word).trim();
            if (ctx.measureText(next).width > 925 && row) {
                rows.push(row);
                row = word;
            } else row = next;
        }
        rows.push(row);
        const line = size * 1.24;
        if (
            rows.length * line > canvas.height - 350 ||
            rows.some((t) => ctx.measureText(t).width > 925)
        )
            continue;
        rows.forEach((t, j) =>
            ctx.fillText(
                t,
                76,
                (canvas.height - rows.length * line) / 2 + size + 30 + j * line,
            ),
        );
        ctx.fillStyle = accent;
        ctx.fillRect(76, canvas.height - 86, 928, 3);
        return true;
    }
    return false;
}
watchEffect(() => {
    if (preview.value && slides.value.length) paint(preview.value, index.value);
});
async function attach() {
    busy.value = true;
    error.value = '';
    try {
        const files: File[] = [];
        const canvas = document.createElement('canvas');
        for (let i = 0; i < slides.value.length; i++) {
            if (!slides.value[i].trim() || !paint(canvas, i)) {
                index.value = i;
                throw new Error(
                    'Shorten the text or fill the empty slide before attaching.',
                );
            }
            const blob = await new Promise<Blob | null>((resolve) =>
                canvas.toBlob(resolve, 'image/jpeg', 0.95),
            );
            if (!blob) throw new Error('Image export failed.');
            files.push(
                new File([blob], 'slide-' + (i + 1) + '.jpg', {
                    type: 'image/jpeg',
                }),
            );
        }
        if (props.embedded) emit('attach', files);
        else
            openPostComposer({
                socialAccountIds: channel.value ? [channel.value] : [],
                draft: {
                    content: topic.value,
                    files,
                    media: [],
                    label_ids: [],
                    scheduled_at: null,
                },
            });
    } catch (e) {
        error.value =
            e instanceof Error ? e.message : 'Could not export slides.';
    } finally {
        busy.value = false;
    }
}
</script>
<template>
    <section class="space-y-4 rounded-lg border bg-card p-5 text-sm">
        <div class="flex items-center justify-between">
            <h3 class="font-heading text-lg font-semibold">Carousel editor</h3>
            <select
                v-model="ratio"
                aria-label="Slide size"
                class="rounded border bg-background p-2"
            >
                <option>4:5</option>
                <option>1:1</option>
            </select>
        </div>
        <fieldset :disabled="busy" class="space-y-3">
            <template v-if="!slides.length">
                <label class="block"
                    >Cover<input
                        v-model="topic"
                        maxlength="200"
                        class="mt-1 w-full rounded border bg-background p-2"
                /></label>
                <label class="block"
                    >One slide per line<textarea
                        v-model="points"
                        rows="5"
                        class="mt-1 w-full rounded border bg-background p-2"
                        placeholder="Add up to eight points"
                    />
                </label>
                <label class="block"
                    >Closing line<input
                        v-model="closing"
                        maxlength="200"
                        class="mt-1 w-full rounded border bg-background p-2"
                /></label>
                <button
                    type="button"
                    class="rounded bg-foreground px-4 py-2 text-background"
                    :disabled="!topic.trim() || !closing.trim()"
                    @click="build"
                >
                    Preview slides
                </button>
            </template>
            <template v-else>
                <canvas
                    ref="preview"
                    class="mx-auto max-h-[36vh] max-w-full"
                    aria-label="Slide preview"
                />
                <div class="flex flex-wrap justify-center gap-2">
                    <button
                        v-for="(_, i) in slides"
                        :key="i"
                        type="button"
                        :aria-pressed="index === i"
                        class="size-8 rounded border aria-pressed:bg-foreground aria-pressed:text-background"
                        @click="index = i"
                    >
                        {{ i + 1 }}
                    </button>
                </div>
                <textarea
                    v-model="slides[index]"
                    aria-label="Slide text"
                    rows="3"
                    class="w-full rounded border bg-background p-2"
                />
                <div class="flex flex-wrap gap-4 text-xs">
                    <label
                        v-for="(label, key) in {
                            bg: 'Paper',
                            fg: 'Text',
                            accent: 'Line',
                        }"
                        :key="key"
                        class="flex items-center gap-2"
                        >{{ label
                        }}<input v-model="colors[key]" type="color" class="w-8"
                    /></label>
                </div>
                <div class="flex flex-wrap justify-between gap-3">
                    <button
                        type="button"
                        @click="
                            topic = slides[0];
                            points = slides.slice(1, -1).join('\n');
                            closing = slides[slides.length - 1];
                            slides = [];
                        "
                    >
                        Edit outline</button
                    ><button
                        type="button"
                        class="rounded bg-foreground px-4 py-2 text-background"
                        @click="attach"
                    >
                        {{ embedded ? 'Attach slides' : 'Open in composer' }}
                    </button>
                </div>
            </template>
        </fieldset>
        <p v-if="busy" role="status">Preparing slides…</p>
        <p v-if="error" role="alert" class="text-destructive">{{ error }}</p>
    </section>
</template>
