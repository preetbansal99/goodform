import { configureEcho } from '@laravel/echo-vue';

const reverbKey =
    typeof import.meta.env.VITE_REVERB_APP_KEY === 'string'
        ? import.meta.env.VITE_REVERB_APP_KEY.trim()
        : '';
const reverbHost =
    typeof import.meta.env.VITE_REVERB_HOST === 'string'
        ? import.meta.env.VITE_REVERB_HOST.trim()
        : '';

if (reverbKey === '' || reverbKey === 'your-reverb-key' || reverbHost === '') {
    configureEcho({
        broadcaster: 'null',
        withoutInterceptors: true,
    });
} else {
    configureEcho({
        broadcaster: 'reverb',
        key: reverbKey,
        wsHost: reverbHost,
        wsPort: Number(import.meta.env.VITE_REVERB_PORT || 80),
        wssPort: Number(import.meta.env.VITE_REVERB_PORT || 443),
        forceTLS: (import.meta.env.VITE_REVERB_SCHEME ?? 'https') === 'https',
        enabledTransports: ['ws', 'wss'],
    });
}
