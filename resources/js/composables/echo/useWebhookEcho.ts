import { echoIsConfigured, useEcho } from '@laravel/echo-vue';

export const useWebhookEcho = <T = unknown>(
    webhookId: string,
    event: string | string[],
    callback: (payload: T) => void,
) => {
    if (!echoIsConfigured()) {
        return;
    }

    return useEcho<T>(`webhook.${webhookId}.logs`, event, callback);
};
