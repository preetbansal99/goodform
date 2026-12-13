export type DesignVibe =
    | 'editorial'
    | 'cult_brand'
    | 'swiss_grid'
    | 'frosted_story';

export type VisualSource = 'chatgpt' | 'openai' | 'svg';

export interface GeneratedVisual {
    id: string;
    index: number;
    title: string;
    angle: string;
    prompt: string;
    image_data_uri: string;
    image_source: VisualSource;
    width: number;
    height: number;
    filename: string;
}

export interface GeneratedVisualsResponse {
    vibe: DesignVibe;
    aspect_ratio: string;
    provider: string;
    images: GeneratedVisual[];
}

export const DESIGN_VIBES: ReadonlyArray<{
    value: DesignVibe;
    label: string;
    hint: string;
}> = [
    { value: 'editorial', label: 'Editorial', hint: 'Warm tactile daylight' },
    { value: 'cult_brand', label: 'Cult Brand', hint: 'High-contrast minimal' },
    { value: 'swiss_grid', label: 'Swiss Grid', hint: 'Poster geometry' },
    { value: 'frosted_story', label: 'Frosted Story', hint: 'Calm 9:16 glass' },
];

export const VISUAL_SOURCE_LABEL: Record<VisualSource, string> = {
    chatgpt: 'ChatGPT',
    openai: 'OpenAI',
    svg: 'Studio SVG',
};

function decodeBase64ToBytes(b64: string): Uint8Array<ArrayBuffer> {
    const binary = atob(b64);
    const bytes = new Uint8Array(new ArrayBuffer(binary.length));
    for (let i = 0; i < binary.length; i++) {
        bytes[i] = binary.charCodeAt(i);
    }
    return bytes;
}

function extractSvgText(dataUri: string): string {
    const commaIdx = dataUri.indexOf(',');
    const meta = dataUri.slice(0, commaIdx);
    const payload = dataUri.slice(commaIdx + 1);
    if (meta.includes(';base64')) {
        return new TextDecoder().decode(decodeBase64ToBytes(payload));
    }
    return decodeURIComponent(payload);
}

async function rasterizeToPngBlob(
    srcUrl: string,
    width: number,
    height: number,
): Promise<Blob> {
    const img = await new Promise<HTMLImageElement>((resolve, reject) => {
        const el = new Image();
        el.decoding = 'async';
        el.onload = () => resolve(el);
        el.onerror = () => reject(new Error('Failed to decode visual image'));
        el.src = srcUrl;
    });

    const targetW = width || img.naturalWidth || 1080;
    const targetH = height || img.naturalHeight || 1350;
    const maxEdge = 1920;
    const scale = Math.min(1, maxEdge / Math.max(targetW, targetH));

    const canvas = document.createElement('canvas');
    canvas.width = Math.max(1, Math.round(targetW * scale));
    canvas.height = Math.max(1, Math.round(targetH * scale));

    const ctx = canvas.getContext('2d');
    if (!ctx) {
        throw new Error('Canvas 2D context unavailable');
    }

    ctx.imageSmoothingEnabled = true;
    ctx.imageSmoothingQuality = 'high';
    ctx.drawImage(img, 0, 0, canvas.width, canvas.height);

    const blob = await new Promise<Blob | null>((resolve) =>
        canvas.toBlob(resolve, 'image/png'),
    );
    if (!blob) {
        throw new Error('Failed to encode PNG blob');
    }
    return blob;
}

export async function visualToPngFile(
    visual: GeneratedVisual,
    index: number,
): Promise<File> {
    const filename = visual.filename || `goodform-visual-${index + 1}.png`;
    const uri = visual.image_data_uri;

    if (uri.startsWith('data:image/png;base64,')) {
        const bytes = decodeBase64ToBytes(
            uri.slice('data:image/png;base64,'.length),
        );
        return new File([bytes], filename, { type: 'image/png' });
    }

    if (uri.startsWith('data:image/svg+xml')) {
        const svgText = extractSvgText(uri);
        const svgBlob = new Blob([svgText], {
            type: 'image/svg+xml;charset=utf-8',
        });
        const objectUrl = URL.createObjectURL(svgBlob);
        try {
            const pngBlob = await rasterizeToPngBlob(
                objectUrl,
                visual.width,
                visual.height,
            );
            return new File([pngBlob], filename, { type: 'image/png' });
        } finally {
            URL.revokeObjectURL(objectUrl);
        }
    }

    const pngBlob = await rasterizeToPngBlob(uri, visual.width, visual.height);
    return new File([pngBlob], filename, { type: 'image/png' });
}
