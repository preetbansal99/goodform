import { ref, type Ref } from 'vue';

const agentPath = '/workspace/agent';

export interface AgentNativeActionPrivacy {
    persistInChatHistory: boolean;
    persistInBrowser: boolean;
    requiresHumanReview: boolean;
}

export interface AgentNativeActionCatalogItem {
    name: string;
    description: string;
    httpMethod: string;
    ability: string;
    privacy: AgentNativeActionPrivacy;
    schema: Record<string, unknown>;
}

export interface AgentNativeStateEntry {
    value: Record<string, unknown>;
    version: number;
    updated_by_surface: string;
    updated_at: string | null;
}

export interface AgentNativeSpecialist {
    key: string;
    description: string;
    allowed_capabilities: string[];
}

export interface ActionMutationResult<T = Record<string, unknown>> {
    data: T;
    meta: {
        action: string;
        privacy: AgentNativeActionPrivacy;
    };
}

function readCsrfToken(): string {
    if (typeof document === 'undefined') {
        return '';
    }
    const meta = document.querySelector<HTMLMetaElement>('meta[name="csrf-token"]');
    return meta?.content ?? '';
}

export function jsonHeaders(extra: Record<string, string> = {}): Record<string, string> {
    const csrf = readCsrfToken();
    return {
        Accept: 'application/json',
        'Content-Type': 'application/json',
        ...(csrf ? { 'X-CSRF-TOKEN': csrf } : {}),
        ...extra,
    };
}

export function useActionQuery<T = Record<string, unknown>>(actionName: string) {
    const data: Ref<T | null> = ref(null);
    const loading = ref(false);
    const error = ref<string | null>(null);
    const privacy = ref<AgentNativeActionPrivacy | null>(null);

    async function execute(args: Record<string, unknown> = {}): Promise<T | null> {
        loading.value = true;
        error.value = null;

        try {
            const response = await fetch(`${agentPath}/actions/${encodeURIComponent(actionName)}`, {
                method: 'POST',
                credentials: 'same-origin',
                headers: jsonHeaders(),
                body: JSON.stringify({ arguments: args }),
            });

            const body = (await response.json()) as ActionMutationResult<T> & { message?: string };
            if (!response.ok) {
                throw new Error(body.message || `Action ${actionName} failed (${response.status}).`);
            }

            privacy.value = body.meta?.privacy ?? null;
            data.value = body.data;
            return body.data;
        } catch (err) {
            error.value = err instanceof Error ? err.message : 'Action request failed.';
            return null;
        } finally {
            loading.value = false;
        }
    }

    return { data, loading, error, privacy, execute };
}

export function useActionMutation<T = Record<string, unknown>>(actionName: string) {
    const loading = ref(false);
    const error = ref<string | null>(null);

    async function mutate(
        args: Record<string, unknown> = {},
        idempotencyKey?: string,
    ): Promise<ActionMutationResult<T> | null> {
        loading.value = true;
        error.value = null;

        try {
            const extraHeaders: Record<string, string> = {};
            if (idempotencyKey) {
                extraHeaders['Idempotency-Key'] = idempotencyKey;
            }

            const response = await fetch(`${agentPath}/actions/${encodeURIComponent(actionName)}`, {
                method: 'POST',
                credentials: 'same-origin',
                headers: jsonHeaders(extraHeaders),
                body: JSON.stringify({ arguments: args }),
            });

            const body = (await response.json()) as ActionMutationResult<T> & { message?: string };
            if (!response.ok) {
                throw new Error(body.message || `Action ${actionName} failed (${response.status}).`);
            }

            return body;
        } catch (err) {
            error.value = err instanceof Error ? err.message : 'Mutation failed.';
            return null;
        } finally {
            loading.value = false;
        }
    }

    return { loading, error, mutate };
}

export function useApplicationState(key: string) {
    const syncing = ref(false);
    const error = ref<string | null>(null);

    async function sync(value: Record<string, unknown>): Promise<boolean> {
        syncing.value = true;
        error.value = null;

        try {
            const response = await fetch(`${agentPath}/state/${encodeURIComponent(key)}`, {
                method: 'PUT',
                credentials: 'same-origin',
                headers: jsonHeaders(),
                body: JSON.stringify({ value, surface: 'ui' }),
            });

            if (!response.ok) {
                throw new Error(`Failed to sync application state [${key}] (${response.status}).`);
            }

            return true;
        } catch (err) {
            error.value = err instanceof Error ? err.message : 'State sync failed.';
            return false;
        } finally {
            syncing.value = false;
        }
    }

    async function clear(): Promise<boolean> {
        syncing.value = true;
        error.value = null;

        try {
            const response = await fetch(`${agentPath}/state/${encodeURIComponent(key)}`, {
                method: 'DELETE',
                credentials: 'same-origin',
                headers: jsonHeaders(),
            });

            return response.ok;
        } catch (err) {
            error.value = err instanceof Error ? err.message : 'State clear failed.';
            return false;
        } finally {
            syncing.value = false;
        }
    }

    return { syncing, error, sync, clear };
}

export async function fetchActionCatalog(): Promise<AgentNativeActionCatalogItem[]> {
    const response = await fetch(`${agentPath}/actions`, {
        method: 'GET',
        credentials: 'same-origin',
        headers: jsonHeaders(),
    });
    if (!response.ok) {
        throw new Error('Could not load the agent action list.');
    }
    const body = (await response.json()) as { data?: AgentNativeActionCatalogItem[] };
    return body.data ?? [];
}

export async function delegateToSpecialist(payload: {
    specialist: string;
    goal: string;
    input?: Record<string, unknown>;
}): Promise<{ id: string; agent_type: string; status: string }> {
    const response = await fetch(`${agentPath}/team/delegate`, {
        method: 'POST',
        credentials: 'same-origin',
        headers: jsonHeaders(),
        body: JSON.stringify(payload),
    });

    const body = (await response.json()) as {
        data?: { id: string; agent_type: string; status: string };
        message?: string;
    };
    if (response.status === 401 || response.status === 419) {
        throw new Error('Your Goodform session expired. Reload and sign in again.');
    }
    if (!response.ok || !body.data) {
        throw new Error(body.message || 'Could not start the agent run.');
    }
    return body.data;
}
