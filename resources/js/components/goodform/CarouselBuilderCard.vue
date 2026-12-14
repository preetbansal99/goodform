<script setup lang="ts">
import { jsonHeaders } from '@/composables/useAgentNative';
import { openPostComposer } from '@/composables/useGlobalPostComposer';
import {
    DESIGN_VIBES,
    VISUAL_SOURCE_LABEL,
    type DesignVibe,
} from '@/lib/aiVisuals';
import { carousel, outline } from '@/routes/goodform/tools';
import type { SidebarChannel } from '@/types/channel';
import { usePage } from '@inertiajs/vue3';
import { computed, onBeforeUnmount, onMounted, ref, watch } from 'vue';

type AspectRatio = '9:16' | '4:5' | '1:1';
type LayoutStyle = 'classic' | 'frosted_card' | 'editorial' | 'full_bleed';
type RenderMode = 'full_ai_slide' | 'background_only';

interface CarouselTemplateItem {
    id: string;
    name: string;
    aspect_ratio: AspectRatio;
    layout_style: LayoutStyle;
    bg_color: string;
    fg_color: string;
    accent_color: string;
    font_family?: string;
    overlay_opacity?: number;
    image_url: string | null;
    is_preset?: boolean;
}

const BUILTIN_PRESETS: CarouselTemplateItem[] = [
    {
        id: 'preset:dark-editorial',
        name: 'Dark Editorial',
        aspect_ratio: '9:16',
        layout_style: 'editorial',
        bg_color: '#141619',
        fg_color: '#F8FAFC',
        accent_color: '#ECA477',
        overlay_opacity: 0.4,
        image_url: null,
        is_preset: true,
    },
    {
        id: 'preset:frosted-story',
        name: 'Frosted Story',
        aspect_ratio: '9:16',
        layout_style: 'frosted_card',
        bg_color: '#DCE8F7',
        fg_color: '#0F172A',
        accent_color: '#2563EB',
        overlay_opacity: 0.2,
        image_url: null,
        is_preset: true,
    },
    {
        id: 'preset:warm-paper',
        name: 'Warm Paper',
        aspect_ratio: '4:5',
        layout_style: 'classic',
        bg_color: '#FBF5E6',
        fg_color: '#1C1917',
        accent_color: '#C2410C',
        overlay_opacity: 0.25,
        image_url: null,
        is_preset: true,
    },
];

const CANVAS_PRESETS: Record<
    AspectRatio,
    { w: number; h: number; padTop: number; padBottom: number; padX: number }
> = {
    '9:16': { w: 1080, h: 1920, padTop: 220, padBottom: 280, padX: 84 },
    '4:5': { w: 1080, h: 1350, padTop: 96, padBottom: 112, padX: 84 },
    '1:1': { w: 1080, h: 1080, padTop: 84, padBottom: 96, padX: 84 },
};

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
const ratio = ref<AspectRatio>('4:5');
const layoutStyle = ref<LayoutStyle>('classic');
const designVibe = ref<DesignVibe>('frosted_story');
const renderMode = ref<RenderMode>('full_ai_slide');

const slides = ref<string[]>([]);
const slideImages = ref<Record<number, string>>({});
const slideSources = ref<Record<number, 'chatgpt' | 'openai' | 'svg'>>({});
const slideFullAi = ref<Record<number, boolean>>({});
const colors = ref({ bg: '#202420', fg: '#fbf5e6', accent: '#eca477' });
const index = ref(0);
const busy = ref(false);
const generatingImages = ref(false);
const savingTemplate = ref(false);
const error = ref('');
const statusHint = ref('');
const preview = ref<HTMLCanvasElement>();
const templateInput = ref<HTMLInputElement>();
const characterInput = ref<HTMLInputElement>();

const presets = ref<CarouselTemplateItem[]>(BUILTIN_PRESETS);
const workspaceTemplates = ref<CarouselTemplateItem[]>([]);
const selectedTemplateId = ref<string>('');
const autoGenerateImages = ref(false);

const uploadedFile = ref<File | null>(null);
const uploadedPreviewUrl = ref<string | null>(null);
const customTemplateName = ref('');

const characterFile = ref<File | null>(null);
const characterPreviewUrl = ref<string | null>(null);
const characterDescription = ref('');

const imageCache = new Map<string, HTMLImageElement>();
const imageTick = ref(0);

const channel = ref(
    (page.props.channels as SidebarChannel[] | undefined)?.find((c) =>
        c.platform.startsWith('instagram'),
    )?.id,
);

const activeTemplate = computed<CarouselTemplateItem | null>(() => {
    if (!selectedTemplateId.value || selectedTemplateId.value === 'custom-upload') {
        return null;
    }
    return (
        workspaceTemplates.value.find((t) => t.id === selectedTemplateId.value) ??
        presets.value.find((t) => t.id === selectedTemplateId.value) ??
        null
    );
});

const activeTemplateImageUrl = computed<string | null>(() => {
    if (selectedTemplateId.value === 'custom-upload' && uploadedPreviewUrl.value) {
        return uploadedPreviewUrl.value;
    }
    return activeTemplate.value?.image_url ?? null;
});

function csrfHeader(): Record<string, string> {
    const token = document.querySelector<HTMLMetaElement>(
        'meta[name="csrf-token"]',
    )?.content;
    return token ? { 'X-CSRF-TOKEN': token, Accept: 'application/json' } : { Accept: 'application/json' };
}

function fileToDataUri(file: File): Promise<string> {
    return new Promise((resolve, reject) => {
        const reader = new FileReader();
        reader.onload = () => {
            if (typeof reader.result === 'string') {
                resolve(reader.result);
            } else {
                reject(new Error('Could not read file.'));
            }
        };
        reader.onerror = () => reject(new Error('Could not read file.'));
        reader.readAsDataURL(file);
    });
}

function loadCachedImage(src: string | null | undefined): HTMLImageElement | null {
    if (!src) return null;
    const existing = imageCache.get(src);
    if (existing) {
        return existing.complete && existing.naturalWidth > 0 ? existing : null;
    }
    const img = new Image();
    img.crossOrigin = 'anonymous';
    img.onload = () => {
        imageTick.value++;
    };
    img.src = src;
    imageCache.set(src, img);
    return img.complete && img.naturalWidth > 0 ? img : null;
}

async function ensureImageLoaded(src: string | null | undefined): Promise<HTMLImageElement | null> {
    if (!src) return null;
    const cached = imageCache.get(src);
    if (cached && cached.complete && cached.naturalWidth > 0) {
        return cached;
    }
    return new Promise((resolve) => {
        const img = cached ?? new Image();
        img.crossOrigin = 'anonymous';
        img.onload = () => {
            imageCache.set(src, img);
            resolve(img);
        };
        img.onerror = () => resolve(null);
        if (!cached) {
            img.src = src;
            imageCache.set(src, img);
        }
    });
}

function sampleImageLuminance(img: HTMLImageElement): number | null {
    try {
        const probe = document.createElement('canvas');
        probe.width = 16;
        probe.height = 16;
        const pctx = probe.getContext('2d');
        if (!pctx) return null;
        pctx.drawImage(img, 0, 0, 16, 16);
        const data = pctx.getImageData(0, 0, 16, 16).data;
        let total = 0;
        const count = data.length / 4;
        for (let k = 0; k < data.length; k += 4) {
            total += relLuminance(data[k], data[k + 1], data[k + 2]);
        }
        return count > 0 ? total / count : null;
    } catch {
        return null;
    }
}

async function fetchTemplates() {
    try {
        const res = await fetch('/workspace/tools/carousel-templates', {
            headers: jsonHeaders(),
        });
        if (!res.ok) return;
        const payload = await res.json();
        if (Array.isArray(payload?.data?.presets) && payload.data.presets.length) {
            presets.value = payload.data.presets;
        }
        if (Array.isArray(payload?.data?.templates)) {
            workspaceTemplates.value = payload.data.templates;
        }
    } catch {
        // Non-blocking: built-in presets remain available offline
    }
}

onMounted(async () => {
    void fetchTemplates();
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

onBeforeUnmount(() => {
    if (uploadedPreviewUrl.value) {
        URL.revokeObjectURL(uploadedPreviewUrl.value);
    }
    if (characterPreviewUrl.value) {
        URL.revokeObjectURL(characterPreviewUrl.value);
    }
});

function onTemplateSelect() {
    const tpl = activeTemplate.value;
    if (!tpl) return;
    colors.value = {
        bg: tpl.bg_color,
        fg: tpl.fg_color,
        accent: tpl.accent_color,
    };
    layoutStyle.value = tpl.layout_style;
    if (tpl.aspect_ratio) {
        ratio.value = tpl.aspect_ratio;
    }
}

function triggerTemplateUpload() {
    templateInput.value?.click();
}

function onTemplateFileChange(event: Event) {
    const input = event.target as HTMLInputElement;
    const file = input.files?.[0];
    if (!file) return;
    if (uploadedPreviewUrl.value) {
        URL.revokeObjectURL(uploadedPreviewUrl.value);
    }
    uploadedFile.value = file;
    uploadedPreviewUrl.value = URL.createObjectURL(file);
    customTemplateName.value = file.name.replace(/\.[^.]+$/, '').slice(0, 80) || 'My Template';
    selectedTemplateId.value = 'custom-upload';
    input.value = '';
}

function clearUploadedTemplate() {
    if (uploadedPreviewUrl.value) {
        URL.revokeObjectURL(uploadedPreviewUrl.value);
    }
    uploadedFile.value = null;
    uploadedPreviewUrl.value = null;
    customTemplateName.value = '';
    if (selectedTemplateId.value === 'custom-upload') {
        selectedTemplateId.value = '';
    }
}

function triggerCharacterUpload() {
    characterInput.value?.click();
}

function onCharacterFileChange(event: Event) {
    const input = event.target as HTMLInputElement;
    const file = input.files?.[0];
    if (!file) return;
    if (characterPreviewUrl.value) {
        URL.revokeObjectURL(characterPreviewUrl.value);
    }
    characterFile.value = file;
    characterPreviewUrl.value = URL.createObjectURL(file);
    input.value = '';
}

function clearCharacter() {
    if (characterPreviewUrl.value) {
        URL.revokeObjectURL(characterPreviewUrl.value);
    }
    characterFile.value = null;
    characterPreviewUrl.value = null;
}

async function saveCustomTemplate() {
    if (!uploadedFile.value) return;
    savingTemplate.value = true;
    error.value = '';
    try {
        const form = new FormData();
        form.append('name', customTemplateName.value.trim() || 'My Template');
        form.append('aspect_ratio', ratio.value);
        form.append('layout_style', layoutStyle.value);
        form.append('bg_color', colors.value.bg);
        form.append('fg_color', colors.value.fg);
        form.append('accent_color', colors.value.accent);
        form.append('background_image', uploadedFile.value);

        const res = await fetch('/workspace/tools/carousel-templates', {
            method: 'POST',
            headers: csrfHeader(),
            body: form,
        });
        const payload = await res.json();
        if (!res.ok) {
            throw new Error(payload?.message || 'Could not save template.');
        }
        const saved = payload.data as CarouselTemplateItem;
        workspaceTemplates.value = [saved, ...workspaceTemplates.value];
        clearUploadedTemplate();
        selectedTemplateId.value = saved.id;
    } catch (e) {
        error.value =
            e instanceof Error ? e.message : 'Could not save template.';
    } finally {
        savingTemplate.value = false;
    }
}

async function build() {
    busy.value = true;
    error.value = '';
    statusHint.value = '';
    try {
        const items = points.value
            .split('\n')
            .map((s) => s.trim())
            .filter(Boolean);
        if (!items.length || items.length > 8)
            throw new Error('Enter one to eight lines, one per slide.');

        const tpl = activeTemplate.value;
        const isUuidTemplate = tpl && !tpl.is_preset;

        const res = await fetch(carousel.url(), {
            method: 'POST',
            headers: jsonHeaders(),
            body: JSON.stringify({
                topic: topic.value,
                points: items,
                cta: closing.value,
                aspect_ratio: ratio.value,
                template_id: isUuidTemplate ? tpl.id : null,
                auto_generate_images: false,
            }),
        });
        const data = await res.json();
        if (!res.ok) throw new Error(data.message);

        if (tpl) {
            colors.value = {
                bg: tpl.bg_color,
                fg: tpl.fg_color,
                accent: tpl.accent_color,
            };
            layoutStyle.value = tpl.layout_style;
        } else if (selectedTemplateId.value !== 'custom-upload') {
            colors.value = data.data.theme;
            layoutStyle.value = (data.data.layout_style as LayoutStyle) || 'classic';
        }

        const builtSlides = data.data.slides as Array<{
            index: number;
            kind: string;
            headline: string;
            body: string;
            image_data_uri?: string;
        }>;
        slides.value = builtSlides.map((s) =>
            s.kind === 'cover' ? s.headline : s.body,
        );
        slideImages.value = {};
        slideSources.value = {};
        slideFullAi.value = {};
        index.value = 0;

        if (autoGenerateImages.value) {
            void generateVisuals(null);
        }
    } catch (e) {
        error.value =
            e instanceof Error ? e.message : 'Could not build slides.';
    } finally {
        busy.value = false;
    }
}

async function generateVisuals(singleIndex: number | null = null) {
    if (!slides.value.length) return;
    generatingImages.value = true;
    error.value = '';
    statusHint.value = '';
    try {
        const targetSlides =
            singleIndex !== null
                ? [
                      {
                          index: singleIndex + 1,
                          kind: singleIndex === 0 ? 'cover' : 'body',
                          headline: slides.value[singleIndex],
                          body: slides.value[singleIndex],
                      },
                  ]
                : slides.value.map((text, i) => ({
                      index: i + 1,
                      kind: i === 0 ? 'cover' : 'body',
                      headline: text,
                      body: text,
                  }));

        const tpl = activeTemplate.value;
        const isUuidTemplate = tpl && !tpl.is_preset;
        const templateImageDataUri =
            selectedTemplateId.value === 'custom-upload' && uploadedFile.value
                ? await fileToDataUri(uploadedFile.value)
                : null;
        const characterImageDataUri = characterFile.value
            ? await fileToDataUri(characterFile.value)
            : null;

        const res = await fetch('/workspace/tools/carousel/images', {
            method: 'POST',
            headers: jsonHeaders(),
            body: JSON.stringify({
                topic: topic.value,
                aspect_ratio: ratio.value,
                vibe: designVibe.value,
                render_mode: renderMode.value,
                template_id: isUuidTemplate ? tpl.id : null,
                template_image_data_uri: templateImageDataUri,
                character_image_data_uri: characterImageDataUri,
                character_description: characterDescription.value.trim() || null,
                theme: colors.value,
                slides: targetSlides,
            }),
        });
        const payload = await res.json();
        if (!res.ok) {
            throw new Error(payload?.message || 'Could not generate slide images.');
        }

        const updated = { ...slideImages.value };
        const updatedSources = { ...slideSources.value };
        const updatedFullAi = { ...slideFullAi.value };
        const items = (payload?.data?.images ?? []) as Array<{
            index: number;
            image_data_uri: string;
            image_source?: 'chatgpt' | 'openai' | 'svg';
        }>;
        items.forEach((item) => {
            const targetIdx = item.index - 1;
            if (targetIdx >= 0 && item.image_data_uri) {
                updated[targetIdx] = item.image_data_uri;
                const src = item.image_source ?? 'svg';
                updatedSources[targetIdx] = src;
                updatedFullAi[targetIdx] =
                    renderMode.value === 'full_ai_slide' && src !== 'svg';
            }
        });
        slideImages.value = updated;
        slideSources.value = updatedSources;
        slideFullAi.value = updatedFullAi;

        if (payload?.data?.provider === 'svg') {
            statusHint.value =
                'Rendered offline SVG fallback. Connect ChatGPT in Brain Studio or set OPENAI_API_KEY for live AI template + character images.';
        } else {
            const label =
                payload?.data?.provider === 'chatgpt'
                    ? 'ChatGPT AI'
                    : 'OpenAI AI';
            statusHint.value = `Generated with ${label} (${designVibe.value.replace('_', ' ')} anti-slop skill).`;
        }
    } catch (e) {
        error.value =
            e instanceof Error ? e.message : 'Could not generate slide images.';
    } finally {
        generatingImages.value = false;
    }
}

function clearSlideVisual(slideIdx: number) {
    const next = { ...slideImages.value };
    const nextSources = { ...slideSources.value };
    const nextFullAi = { ...slideFullAi.value };
    delete next[slideIdx];
    delete nextSources[slideIdx];
    delete nextFullAi[slideIdx];
    slideImages.value = next;
    slideSources.value = nextSources;
    slideFullAi.value = nextFullAi;
}

function hexToRgb(hex: string): [number, number, number] {
    const clean = hex.replace('#', '').padEnd(6, '0');
    return [
        parseInt(clean.slice(0, 2), 16) || 0,
        parseInt(clean.slice(2, 4), 16) || 0,
        parseInt(clean.slice(4, 6), 16) || 0,
    ];
}

function relLuminance(r: number, g: number, b: number): number {
    const toLin = (c: number) => {
        const s = c / 255;
        return s <= 0.03928 ? s / 12.92 : ((s + 0.055) / 1.055) ** 2.4;
    };
    return 0.2126 * toLin(r) + 0.7152 * toLin(g) + 0.0722 * toLin(b);
}

function contrastRatio(l1: number, l2: number): number {
    return (Math.max(l1, l2) + 0.05) / (Math.min(l1, l2) + 0.05);
}

function resolveSafeTextColor(requestedHex: string, bgLum: number): string {
    const [r, g, b] = hexToRgb(requestedHex);
    if (contrastRatio(relLuminance(r, g, b), bgLum) >= 4.5) return requestedHex;
    return contrastRatio(1, bgLum) >= contrastRatio(0, bgLum)
        ? '#F8FAFC'
        : '#0F172A';
}

function drawCoverImage(
    ctx: CanvasRenderingContext2D,
    img: HTMLImageElement,
    dx: number,
    dy: number,
    dw: number,
    dh: number,
) {
    const iw = img.naturalWidth;
    const ih = img.naturalHeight;
    if (!iw || !ih) return;
    const imgRatio = iw / ih;
    const boxRatio = dw / dh;
    let sx = 0;
    let sy = 0;
    let sw = iw;
    let sh = ih;
    if (imgRatio > boxRatio) {
        sw = ih * boxRatio;
        sx = (iw - sw) / 2;
    } else {
        sh = iw / boxRatio;
        sy = (ih - sh) / 2;
    }
    ctx.drawImage(img, sx, sy, sw, sh, dx, dy, dw, dh);
}

function wrapText(
    ctx: CanvasRenderingContext2D,
    text: string,
    maxWidth: number,
): string[] {
    const rows: string[] = [];
    for (const para of text.replace(/\r/g, '').split('\n')) {
        const words = para.split(/\s+/).filter(Boolean);
        if (!words.length) {
            rows.push('');
            continue;
        }
        let line = '';
        for (const word of words) {
            const candidate = line ? `${line} ${word}` : word;
            if (ctx.measureText(candidate).width <= maxWidth) {
                line = candidate;
            } else {
                if (line) rows.push(line);
                if (ctx.measureText(word).width > maxWidth) {
                    let chunk = '';
                    for (const ch of word) {
                        if (ctx.measureText(chunk + ch).width > maxWidth && chunk) {
                            rows.push(chunk);
                            chunk = ch;
                        } else {
                            chunk += ch;
                        }
                    }
                    line = chunk;
                } else {
                    line = word;
                }
            }
        }
        if (line) rows.push(line);
    }
    return rows;
}

function fitTextToBox(
    ctx: CanvasRenderingContext2D,
    text: string,
    maxWidth: number,
    maxHeight: number,
    fontSpec: (size: number) => string,
    maxSize: number,
    minSize = 24,
    lineHeightRatio = 1.26,
) {
    let fontSize = maxSize;
    let lines: string[] = [];
    while (fontSize >= minSize) {
        ctx.font = fontSpec(fontSize);
        lines = wrapText(ctx, text, maxWidth);
        const lh = Math.round(fontSize * lineHeightRatio);
        if (lines.length * lh <= maxHeight) {
            return { fontSize, lineHeightPx: lh, lines };
        }
        fontSize -= 2;
    }
    fontSize = minSize;
    ctx.font = fontSpec(fontSize);
    const lh = Math.round(fontSize * lineHeightRatio);
    const maxLines = Math.max(1, Math.floor(maxHeight / lh));
    lines = wrapText(ctx, text, maxWidth);
    if (lines.length > maxLines) {
        lines = lines.slice(0, maxLines);
        let last = lines[maxLines - 1].replace(/[.,;:!?\s]+$/, '');
        while (last.length > 1 && ctx.measureText(`${last}…`).width > maxWidth) {
            last = last.slice(0, -1).trimEnd();
        }
        lines[maxLines - 1] = `${last}…`;
    }
    return { fontSize, lineHeightPx: lh, lines };
}

function drawProgressAndCounter(
    ctx: CanvasRenderingContext2D,
    x: number,
    y: number,
    width: number,
    progress: number,
    counter: string,
    accent: string,
    ink: string,
) {
    ctx.fillStyle = ink;
    ctx.globalAlpha = 0.16;
    ctx.fillRect(x, y, width, 8);
    ctx.globalAlpha = 1;
    ctx.fillStyle = accent;
    ctx.fillRect(x, y, Math.max(24, width * progress), 8);

    ctx.fillStyle = ink;
    ctx.globalAlpha = 0.72;
    ctx.font = '600 28px system-ui, -apple-system, sans-serif';
    ctx.textAlign = 'left';
    ctx.textBaseline = 'top';
    ctx.fillText(counter, x, y + 28);
    ctx.globalAlpha = 1;
}

function paint(
    canvas: HTMLCanvasElement,
    i: number,
    resolvedBgImg?: HTMLImageElement | null,
): boolean {
    const preset = CANVAS_PRESETS[ratio.value];
    const { w, h, padTop, padBottom, padX } = preset;
    canvas.width = w;
    canvas.height = h;
    const ctx = canvas.getContext('2d');
    if (!ctx) return false;

    const text = (slides.value[i] ?? '').trim();
    if (!text) return false;

    const { bg, fg, accent } = colors.value;
    const [br, bgg, bb] = hexToRgb(bg);
    let backdropLum = relLuminance(br, bgg, bb);

    ctx.fillStyle = bg;
    ctx.fillRect(0, 0, w, h);

    const imgSrc = slideImages.value[i] ?? activeTemplateImageUrl.value;
    const bgImg = resolvedBgImg !== undefined ? resolvedBgImg : loadCachedImage(imgSrc);
    if (bgImg) {
        drawCoverImage(ctx, bgImg, 0, 0, w, h);
        const sampledLum = sampleImageLuminance(bgImg);
        if (sampledLum !== null) {
            backdropLum = sampledLum;
        }
    }

    // If this slide was generated in AI Full Slide mode by a live AI provider,
    // render the finished AI image cleanly without stamping a canvas card over it.
    if (bgImg && slideImages.value[i] && slideFullAi.value[i]) {
        return true;
    }

    const safeW = w - padX * 2;
    const safeBottom = h - padBottom;
    const progress = (i + 1) / Math.max(1, slides.value.length);
    const counter = `${String(i + 1).padStart(2, '0')} / ${String(slides.value.length).padStart(2, '0')}`;

    if (layoutStyle.value === 'classic' && bgImg) {
        ctx.fillStyle = backdropLum > 0.5 ? 'rgba(255,255,255,0.68)' : 'rgba(10,12,16,0.52)';
        ctx.fillRect(0, 0, w, h);
        backdropLum = backdropLum > 0.5 ? 0.76 : 0.1;
    }

    if (layoutStyle.value === 'full_bleed') {
        const grad = ctx.createLinearGradient(0, h * 0.3, 0, h);
        grad.addColorStop(0, 'rgba(0,0,0,0)');
        grad.addColorStop(0.5, 'rgba(0,0,0,0.45)');
        grad.addColorStop(1, 'rgba(0,0,0,0.88)');
        ctx.fillStyle = grad;
        ctx.fillRect(0, 0, w, h);
        backdropLum = 0.05;
    }

    if (layoutStyle.value === 'frosted_card') {
        const cardPad = 64;
        const cardMaxH = safeBottom - padTop - 32;
        const isDark = Boolean(bgImg) && backdropLum < 0.38;
        const cardFill = isDark
            ? 'rgba(18, 20, 26, 0.76)'
            : 'rgba(255, 255, 255, 0.86)';
        const cardStroke = isDark
            ? 'rgba(255, 255, 255, 0.22)'
            : 'rgba(15, 23, 42, 0.12)';
        backdropLum = isDark ? 0.09 : 0.86;

        const ink = resolveSafeTextColor(fg, backdropLum);
        const chromeH = 104;
        const fontSpec = (sz: number) =>
            `700 ${sz}px system-ui, -apple-system, sans-serif`;
        const fit = fitTextToBox(
            ctx,
            text,
            safeW - cardPad * 2,
            cardMaxH - cardPad * 2 - chromeH,
            fontSpec,
            i === 0 ? 68 : 54,
        );

        const cardH = Math.min(
            cardMaxH,
            Math.max(400, fit.lines.length * fit.lineHeightPx + chromeH + cardPad * 2),
        );
        const cardY = padTop + (safeBottom - padTop - cardH) / 2;

        ctx.save();
        ctx.beginPath();
        ctx.roundRect(padX, cardY, safeW, cardH, 36);
        ctx.shadowColor = 'rgba(15, 23, 42, 0.18)';
        ctx.shadowBlur = 40;
        ctx.shadowOffsetY = 16;
        ctx.fillStyle = cardFill;
        ctx.fill();
        ctx.restore();

        ctx.beginPath();
        ctx.roundRect(padX, cardY, safeW, cardH, 36);
        ctx.lineWidth = 2;
        ctx.strokeStyle = cardStroke;
        ctx.stroke();

        drawProgressAndCounter(
            ctx,
            padX + cardPad,
            cardY + cardPad,
            safeW - cardPad * 2,
            progress,
            counter,
            accent,
            ink,
        );

        ctx.fillStyle = ink;
        ctx.font = fontSpec(fit.fontSize);
        ctx.textAlign = 'left';
        ctx.textBaseline = 'top';
        fit.lines.forEach((line, idx) => {
            ctx.fillText(
                line,
                padX + cardPad,
                cardY + cardPad + chromeH + idx * fit.lineHeightPx,
            );
        });
        return true;
    }

    const ink = resolveSafeTextColor(fg, backdropLum);

    if (layoutStyle.value === 'editorial') {
        const marginX = padX + 16;
        const textW = w - marginX * 2;
        ctx.fillStyle = ink;
        ctx.globalAlpha = 0.65;
        ctx.font = '600 26px system-ui, -apple-system, sans-serif';
        ctx.textAlign = 'left';
        ctx.textBaseline = 'top';
        ctx.fillText(counter, marginX, padTop);
        ctx.globalAlpha = 1;

        ctx.fillStyle = accent;
        ctx.fillRect(marginX, padTop + 44, 72, 4);

        const textTop = padTop + 90;
        const textMaxH = safeBottom - textTop - 44;
        const fontSpec = (sz: number) =>
            i === 0 ? `700 ${sz}px Georgia, serif` : `500 ${sz}px Georgia, serif`;
        const fit = fitTextToBox(
            ctx,
            text,
            textW,
            textMaxH,
            fontSpec,
            i === 0 ? 78 : 56,
            24,
            1.3,
        );
        const startY =
            textTop + Math.max(0, (textMaxH - fit.lines.length * fit.lineHeightPx) * 0.42);
        ctx.fillStyle = ink;
        ctx.font = fontSpec(fit.fontSize);
        fit.lines.forEach((line, idx) => {
            ctx.fillText(line, marginX, startY + idx * fit.lineHeightPx);
        });
        ctx.fillStyle = accent;
        ctx.fillRect(marginX, safeBottom - 10, textW, 3);
        return true;
    }

    if (layoutStyle.value === 'full_bleed') {
        drawProgressAndCounter(ctx, padX, padTop, safeW, progress, counter, accent, '#F8FAFC');
        const fontSpec = (sz: number) =>
            `800 ${sz}px system-ui, -apple-system, sans-serif`;
        const boxH = Math.round((safeBottom - padTop) * 0.46);
        const fit = fitTextToBox(ctx, text, safeW, boxH, fontSpec, i === 0 ? 74 : 56, 24, 1.2);
        const startY = safeBottom - fit.lines.length * fit.lineHeightPx - 12;
        ctx.fillStyle = '#F8FAFC';
        ctx.font = fontSpec(fit.fontSize);
        ctx.textAlign = 'left';
        ctx.textBaseline = 'top';
        fit.lines.forEach((line, idx) => {
            ctx.fillText(line, padX, startY + idx * fit.lineHeightPx);
        });
        return true;
    }

    // Default: classic
    drawProgressAndCounter(ctx, padX, padTop, safeW, progress, counter, accent, ink);
    const textTop = padTop + 108;
    const textMaxH = safeBottom - textTop - 44;
    const fontSpec = (sz: number) =>
        i === 0
            ? `700 ${sz}px Georgia, serif`
            : `600 ${sz}px system-ui, -apple-system, sans-serif`;
    const fit = fitTextToBox(ctx, text, safeW, textMaxH, fontSpec, i === 0 ? 84 : 62);
    const startY =
        textTop + Math.max(0, (textMaxH - fit.lines.length * fit.lineHeightPx) / 2);

    ctx.fillStyle = ink;
    ctx.font = fontSpec(fit.fontSize);
    ctx.textAlign = 'left';
    ctx.textBaseline = 'top';
    fit.lines.forEach((line, idx) => {
        ctx.fillText(line, padX, startY + idx * fit.lineHeightPx);
    });

    ctx.fillStyle = accent;
    ctx.fillRect(padX, safeBottom - 10, safeW, 4);
    return true;
}

watch(
    [
        preview,
        slides,
        index,
        ratio,
        layoutStyle,
        colors,
        slideImages,
        slideFullAi,
        activeTemplateImageUrl,
        imageTick,
    ],
    () => {
        if (preview.value && slides.value.length) {
            paint(preview.value, index.value);
        }
    },
    { deep: true, flush: 'post' },
);

async function attach() {
    busy.value = true;
    error.value = '';
    try {
        const files: File[] = [];
        const canvas = document.createElement('canvas');
        for (let i = 0; i < slides.value.length; i++) {
            const imgSrc = slideImages.value[i] ?? activeTemplateImageUrl.value;
            const resolvedImg = await ensureImageLoaded(imgSrc);
            if (!slides.value[i].trim() || !paint(canvas, i, resolvedImg)) {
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
        <div class="flex items-center justify-between gap-3">
            <h3 class="font-heading text-lg font-semibold">Carousel editor</h3>
            <select
                v-model="ratio"
                aria-label="Slide size"
                class="rounded border bg-background px-2.5 py-1.5 text-xs"
            >
                <option value="9:16">9:16 (Story)</option>
                <option value="4:5">4:5 (Feed)</option>
                <option value="1:1">1:1 (Square)</option>
            </select>
        </div>

        <input
            ref="templateInput"
            type="file"
            accept="image/png,image/jpeg,image/webp"
            class="sr-only"
            @change="onTemplateFileChange"
        />
        <input
            ref="characterInput"
            type="file"
            accept="image/png,image/jpeg,image/webp"
            class="sr-only"
            @change="onCharacterFileChange"
        />

        <fieldset :disabled="busy" class="space-y-3">
            <div class="space-y-2.5 rounded-md border bg-background/40 p-2.5">
                <div class="flex flex-wrap items-center gap-2">
                    <select
                        v-model="selectedTemplateId"
                        aria-label="Template"
                        class="min-w-0 flex-1 rounded border bg-background px-2 py-1.5 text-xs"
                        @change="onTemplateSelect"
                    >
                        <option value="">Brand Profile (Auto)</option>
                        <option
                            v-if="uploadedPreviewUrl"
                            value="custom-upload"
                        >
                            Uploaded: {{ customTemplateName || 'My Template' }}
                        </option>
                        <optgroup label="Presets">
                            <option
                                v-for="tpl in presets"
                                :key="tpl.id"
                                :value="tpl.id"
                            >
                                {{ tpl.name }}
                            </option>
                        </optgroup>
                        <optgroup
                            v-if="workspaceTemplates.length"
                            label="My Templates"
                        >
                            <option
                                v-for="tpl in workspaceTemplates"
                                :key="tpl.id"
                                :value="tpl.id"
                            >
                                {{ tpl.name }}
                            </option>
                        </optgroup>
                    </select>

                    <select
                        v-model="layoutStyle"
                        aria-label="Layout style"
                        class="rounded border bg-background px-2 py-1.5 text-xs"
                    >
                        <option value="classic">Classic</option>
                        <option value="frosted_card">Frosted Card</option>
                        <option value="editorial">Editorial</option>
                        <option value="full_bleed">Full Bleed</option>
                    </select>

                    <button
                        type="button"
                        class="rounded border bg-background px-2.5 py-1.5 text-xs hover:bg-accent"
                        @click="triggerTemplateUpload"
                    >
                        Upload my template
                    </button>
                </div>

                <div
                    v-if="uploadedFile"
                    class="flex flex-wrap items-center gap-2 pt-1 text-xs"
                >
                    <input
                        v-model="customTemplateName"
                        type="text"
                        maxlength="80"
                        placeholder="Template name"
                        class="min-w-0 flex-1 rounded border bg-background px-2 py-1"
                    />
                    <button
                        type="button"
                        class="rounded bg-foreground px-2.5 py-1 text-background disabled:opacity-50"
                        :disabled="savingTemplate"
                        @click="saveCustomTemplate"
                    >
                        {{ savingTemplate ? 'Saving…' : 'Save template' }}
                    </button>
                    <button
                        type="button"
                        class="rounded border px-2 py-1 text-muted-foreground hover:text-foreground"
                        @click="clearUploadedTemplate"
                    >
                        Clear
                    </button>
                </div>

                <!-- Character / Mascot Reference + Anti-Slop Design Skill -->
                <div class="space-y-2 border-t border-border/60 pt-2">
                    <div class="flex flex-wrap items-center gap-2">
                        <img
                            v-if="characterPreviewUrl"
                            :src="characterPreviewUrl"
                            alt="Character reference"
                            class="size-7 rounded border object-cover"
                        />
                        <button
                            type="button"
                            class="rounded border bg-background px-2.5 py-1 text-xs hover:bg-accent"
                            @click="triggerCharacterUpload"
                        >
                            {{
                                characterFile
                                    ? 'Change character'
                                    : 'Upload character'
                            }}
                        </button>
                        <button
                            v-if="characterFile"
                            type="button"
                            class="rounded border px-2 py-1 text-xs text-muted-foreground hover:text-foreground"
                            @click="clearCharacter"
                        >
                            Remove
                        </button>
                        <input
                            v-model="characterDescription"
                            type="text"
                            maxlength="400"
                            placeholder="Character / scene brief (e.g. minimalist campus mascot in blue hoodie)"
                            class="min-w-0 flex-1 rounded border bg-background px-2 py-1 text-xs"
                        />
                    </div>

                    <div class="flex flex-wrap items-center justify-between gap-2">
                        <div class="flex flex-wrap items-center gap-1">
                            <span class="mr-1 text-[11px] font-medium text-muted-foreground">
                                Anti-slop skill:
                            </span>
                            <button
                                v-for="vibe in DESIGN_VIBES"
                                :key="vibe.value"
                                type="button"
                                class="rounded border px-2 py-0.5 text-[11px] font-medium transition"
                                :class="
                                    designVibe === vibe.value
                                        ? 'border-foreground bg-foreground text-background'
                                        : 'border-border bg-background text-muted-foreground hover:text-foreground'
                                "
                                :title="vibe.hint"
                                @click="designVibe = vibe.value"
                            >
                                {{ vibe.label }}
                            </button>
                        </div>

                        <select
                            v-model="renderMode"
                            aria-label="AI render mode"
                            class="rounded border bg-background px-2 py-0.5 text-[11px]"
                        >
                            <option value="full_ai_slide">
                                AI Full Slide (template + character)
                            </option>
                            <option value="background_only">
                                AI Scene + Editable Text Overlay
                            </option>
                        </select>
                    </div>
                </div>
            </div>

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
                <div class="flex flex-wrap items-center justify-between gap-3 pt-1">
                    <button
                        type="button"
                        class="rounded bg-foreground px-4 py-2 text-background"
                        :disabled="!topic.trim() || !closing.trim()"
                        @click="build"
                    >
                        Preview slides
                    </button>
                    <label class="flex cursor-pointer items-center gap-2 text-xs text-muted-foreground">
                        <input
                            v-model="autoGenerateImages"
                            type="checkbox"
                            class="rounded border"
                        />
                        Auto-generate AI slide images
                    </label>
                </div>
            </template>

            <template v-else>
                <div class="relative flex justify-center">
                    <canvas
                        ref="preview"
                        class="mx-auto max-h-[38vh] w-auto max-w-full rounded border border-border/40"
                        aria-label="Slide preview"
                    />
                    <span
                        v-if="slideSources[index]"
                        class="absolute top-2 right-2 rounded-full bg-background/90 px-2 py-0.5 text-[10px] font-medium text-foreground shadow-sm"
                    >
                        {{ VISUAL_SOURCE_LABEL[slideSources[index]] }}
                    </span>
                </div>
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
                <div class="flex flex-wrap items-center justify-between gap-3 text-xs">
                    <div class="flex flex-wrap gap-4">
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
                    <div class="flex flex-wrap items-center gap-2">
                        <button
                            type="button"
                            class="rounded border bg-background px-2.5 py-1 hover:bg-accent disabled:opacity-50"
                            :disabled="generatingImages"
                            @click="generateVisuals(slideImages[index] ? index : null)"
                        >
                            {{
                                generatingImages
                                    ? 'Generating AI…'
                                    : slideImages[index]
                                      ? 'Regenerate AI slide'
                                      : 'Generate AI images'
                            }}
                        </button>
                        <button
                            v-if="slideImages[index]"
                            type="button"
                            class="rounded border px-2 py-1 text-muted-foreground hover:text-foreground"
                            @click="clearSlideVisual(index)"
                        >
                            Clear visual
                        </button>
                    </div>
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
        <p v-if="busy || generatingImages" role="status" class="text-xs text-muted-foreground">
            {{ generatingImages ? 'Generating AI slides using template, character & anti-slop skill…' : 'Preparing slides…' }}
        </p>
        <p v-if="statusHint" class="text-xs text-muted-foreground">
            {{ statusHint }}
        </p>
        <p v-if="error" role="alert" class="text-destructive">{{ error }}</p>
    </section>
</template>
