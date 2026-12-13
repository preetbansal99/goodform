import { configureEcho } from '@laravel/echo-vue';

export type RuntimeReverbConfig = {
    key?: string;
    host?: string;
    port?: number | string;
    scheme?: string;
};

export type RuntimeRealtimeConfig = {
    transport: 'reverb' | 'poll';
    reverb: RuntimeReverbConfig;
};

type GoodformWindow = Window & {
    __GOODFORM_REALTIME__?: RuntimeRealtimeConfig;
    __GOODFORM_REVERB__?: RuntimeReverbConfig;
};

const runtimeWindow =
    typeof window !== 'undefined' ? (window as GoodformWindow) : undefined;

const runtimeRealtime = runtimeWindow?.__GOODFORM_REALTIME__;
const runtimeReverb =
    runtimeRealtime?.reverb ?? runtimeWindow?.__GOODFORM_REVERB__ ?? {};

const rawKey =
    typeof runtimeReverb.key === 'string' && runtimeReverb.key.trim() !== ''
        ? runtimeReverb.key
        : import.meta.env.VITE_REVERB_APP_KEY;
const rawHost =
    typeof runtimeReverb.host === 'string' && runtimeReverb.host.trim() !== ''
        ? runtimeReverb.host
        : import.meta.env.VITE_REVERB_HOST;
const rawPort =
    runtimeReverb.port !== undefined && runtimeReverb.port !== ''
        ? runtimeReverb.port
        : import.meta.env.VITE_REVERB_PORT;
const rawScheme =
    typeof runtimeReverb.scheme === 'string' &&
    runtimeReverb.scheme.trim() !== ''
        ? runtimeReverb.scheme
        : (import.meta.env.VITE_REVERB_SCHEME ?? 'https');

const reverbKey = typeof rawKey === 'string' ? rawKey.trim() : '';
const reverbHost = typeof rawHost === 'string' ? rawHost.trim() : '';

const placeholderKeys = new Set([
    '',
    'your-reverb-key',
    'trypost-reverb-key',
    'change-me-reverb-key',
]);

export const realtimeTransport: 'reverb' | 'poll' =
    runtimeRealtime?.transport === 'poll' ||
    placeholderKeys.has(reverbKey) ||
    reverbHost === ''
        ? 'poll'
        : 'reverb';

if (realtimeTransport === 'poll') {
    configureEcho({
        broadcaster: 'null',
        withoutInterceptors: true,
    });
} else {
    configureEcho({
        broadcaster: 'reverb',
        key: reverbKey,
        wsHost: reverbHost,
        wsPort: Number(rawPort || 80),
        wssPort: Number(rawPort || 443),
        forceTLS: rawScheme === 'https',
        enabledTransports: ['ws', 'wss'],
    });
}
