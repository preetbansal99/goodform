import { computed, reactive, ref, shallowRef } from 'vue';

import { realtimeTransport } from '@/echo';

export type AgentRunStatus =
    | 'queued'
    | 'running'
    | 'awaiting_consent'
    | 'completed'
    | 'failed'
    | 'cancelled'
    | 'timed_out';

export type AgentStep = {
    id: string;
    step_number: number;
    kind: string;
    status: string;
    tool_name: string | null;
    tool_call_id: string | null;
    consent_status: string | null;
    prompt_tokens: number;
    completion_tokens: number;
    cost_micros: number;
    duration_ms: number | null;
    output: Record<string, unknown> | null;
    error_message: string | null;
    started_at: string | null;
    completed_at: string | null;
};

export type AgentRunRecord = {
    id: string;
    workspace_id: string;
    agent_type: string;
    status: AgentRunStatus;
    goal: string;
    current_step: number;
    max_steps: number;
    prompt_tokens: number;
    completion_tokens: number;
    token_budget: number;
    cost_micros: number;
    cost_budget_micros: number;
    brand_profile_hash: string | null;
    error_message: string | null;
    last_heartbeat_at: string | null;
    started_at: string | null;
    completed_at: string | null;
    cancelled_at: string | null;
    created_at: string | null;
    result?: Record<string, unknown> | null;
    steps?: AgentStep[];
};

export type AgentRunEvent = {
    id: string;
    seq: number;
    event_type: string;
    payload: Record<string, unknown>;
    created_at: string | null;
};

type ConsentDraft = {
    note: string;
    dirty: boolean;
};

const TERMINAL_STATUSES = new Set<AgentRunStatus>([
    'completed',
    'failed',
    'cancelled',
    'timed_out',
]);
const agentRunsPath = '/workspace/agent/runs';

const runs = reactive<Record<string, AgentRunRecord>>({});
const eventsByRun = reactive<Record<string, Map<number, AgentRunEvent>>>({});
const lastSeqByRun = reactive<Record<string, number>>({});
const consentDrafts = reactive<Record<string, ConsentDraft>>({});
const subscriberCounts = new Map<string, number>();
const pollTimers = new Map<string, ReturnType<typeof setTimeout>>();
const pollIntervals = new Map<string, number>();
const watchdogTimers = new Map<string, ReturnType<typeof setInterval>>();

const drawerOpen = ref(false);
const activeRunId = ref<string | null>(null);
const loading = ref(false);
const errorMessage = ref<string | null>(null);

// shallowRef + requestAnimationFrame token-delta coalescing buffer
const streamingText = shallowRef('');
let pendingTokenBuffer = '';
let rafScheduled = false;

const flushTokenBuffer = (): void => {
    rafScheduled = false;
    if (pendingTokenBuffer.length === 0) {
        return;
    }
    streamingText.value += pendingTokenBuffer;
    pendingTokenBuffer = '';
};

const enqueueTokenDelta = (delta: string): void => {
    if (!delta) {
        return;
    }
    pendingTokenBuffer += delta;
    if (!rafScheduled && typeof window !== 'undefined') {
        rafScheduled = true;
        window.requestAnimationFrame(flushTokenBuffer);
    }
};

const resetStreamingText = (): void => {
    pendingTokenBuffer = '';
    streamingText.value = '';
};

const csrfToken = (): string => {
    if (typeof document === 'undefined') {
        return '';
    }
    const meta = document.querySelector<HTMLMetaElement>(
        'meta[name="csrf-token"]',
    );
    return meta?.content ?? '';
};

const consentKey = (runId: string, toolCallId: string): string =>
    `${runId}:${toolCallId}`;

const getConsentDraft = (runId: string, toolCallId: string): ConsentDraft => {
    const key = consentKey(runId, toolCallId);
    if (!consentDrafts[key]) {
        consentDrafts[key] = { note: '', dirty: false };
    }
    return consentDrafts[key];
};

const setConsentNote = (
    runId: string,
    toolCallId: string,
    note: string,
): void => {
    const key = consentKey(runId, toolCallId);
    consentDrafts[key] = { note, dirty: true };
};

const clearConsentDraft = (runId: string, toolCallId: string): void => {
    delete consentDrafts[consentKey(runId, toolCallId)];
};

const mergeEvents = (runId: string, incoming: AgentRunEvent[]): number => {
    if (!eventsByRun[runId]) {
        eventsByRun[runId] = new Map<number, AgentRunEvent>();
    }
    const map = eventsByRun[runId];
    let added = 0;
    let maxSeq = lastSeqByRun[runId] ?? 0;

    for (const evt of incoming) {
        if (!map.has(evt.seq)) {
            added++;
        }
        map.set(evt.seq, evt);
        if (evt.seq > maxSeq) {
            maxSeq = evt.seq;
        }
        if (
            evt.event_type === 'token.delta' &&
            typeof evt.payload?.delta === 'string'
        ) {
            enqueueTokenDelta(evt.payload.delta);
        }
    }

    lastSeqByRun[runId] = maxSeq;
    return added;
};

const sortedEventsFor = (runId: string): AgentRunEvent[] => {
    const map = eventsByRun[runId];
    if (!map) {
        return [];
    }
    return Array.from(map.values()).sort((a, b) => a.seq - b.seq);
};

const isTerminal = (status?: AgentRunStatus): boolean =>
    status !== undefined && TERMINAL_STATUSES.has(status);

const fetchRun = async (runId: string): Promise<AgentRunRecord | null> => {
    try {
        const response = await fetch(`${agentRunsPath}/${runId}`, {
            credentials: 'same-origin',
            headers: { Accept: 'application/json' },
        });
        if (!response.ok) {
            throw new Error(`Failed to load agent run (${response.status})`);
        }
        const body = (await response.json()) as { data?: AgentRunRecord };
        if (body.data) {
            runs[runId] = body.data;
            errorMessage.value = null;
            return body.data;
        }
    } catch (error) {
        errorMessage.value =
            error instanceof Error ? error.message : 'Failed to load run.';
    }
    return null;
};

const fetchEventsAfter = async (runId: string): Promise<number> => {
    const afterSeq = lastSeqByRun[runId] ?? 0;
    try {
        const response = await fetch(
            `${agentRunsPath}/${runId}/events?after_seq=${afterSeq}&limit=100`,
            {
                credentials: 'same-origin',
                headers: { Accept: 'application/json' },
            },
        );
        if (!response.ok) {
            return 0;
        }
        const body = (await response.json()) as {
            data?: {
                events?: AgentRunEvent[];
            };
        };
        return mergeEvents(runId, body.data?.events ?? []);
    } catch {
        return 0;
    }
};

const stopPolling = (runId: string): void => {
    const timer = pollTimers.get(runId);
    if (timer) {
        clearTimeout(timer);
        pollTimers.delete(runId);
    }
    pollIntervals.delete(runId);
};

const scheduleAdaptivePoll = (runId: string): void => {
    const timer = pollTimers.get(runId);
    if (timer) {
        clearTimeout(timer);
        pollTimers.delete(runId);
    }
    if ((subscriberCounts.get(runId) ?? 0) <= 0) {
        return;
    }
    const run = runs[runId];
    if (run && isTerminal(run.status)) {
        return;
    }

    const delay = run?.status === 'awaiting_consent' ? 3000 : (pollIntervals.get(runId) ?? 500);
    const poll = setTimeout(async () => {
        const added = await fetchEventsAfter(runId);
        const latest = await fetchRun(runId);
        if (latest && isTerminal(latest.status)) {
            stopPolling(runId);
            return;
        }
        const nextDelay = added > 0 ? 500 : Math.min(2000, delay + 300);
        pollIntervals.set(runId, nextDelay);
        scheduleAdaptivePoll(runId);
    }, delay);

    pollTimers.set(runId, poll);
};

const startHeartbeatWatchdog = (runId: string): void => {
    if (watchdogTimers.has(runId)) {
        return;
    }
    const interval = setInterval(async () => {
        const run = runs[runId];
        if (!run || isTerminal(run.status) || run.status === 'awaiting_consent') {
            return;
        }
        const lastHb = run.last_heartbeat_at
            ? Date.parse(run.last_heartbeat_at)
            : 0;
        if (Date.now() - lastHb > 20_000) {
            await fetchEventsAfter(runId);
            await fetchRun(runId);
        }
    }, 15_000);
    watchdogTimers.set(runId, interval);
};

const stopHeartbeatWatchdog = (runId: string): void => {
    const timer = watchdogTimers.get(runId);
    if (timer) {
        clearInterval(timer);
        watchdogTimers.delete(runId);
    }
};

const subscribeRun = async (runId: string): Promise<void> => {
    const count = (subscriberCounts.get(runId) ?? 0) + 1;
    subscriberCounts.set(runId, count);

    if (count === 1) {
        loading.value = true;
        await Promise.all([fetchRun(runId), fetchEventsAfter(runId)]);
        loading.value = false;
        pollIntervals.set(runId, 500);
        scheduleAdaptivePoll(runId);
        startHeartbeatWatchdog(runId);
    }
};

const releaseRun = (runId: string): void => {
    const nextCount = Math.max(0, (subscriberCounts.get(runId) ?? 1) - 1);
    if (nextCount === 0) {
        subscriberCounts.delete(runId);
        stopPolling(runId);
        stopHeartbeatWatchdog(runId);
    } else {
        subscriberCounts.set(runId, nextCount);
    }
};

const openDrawer = async (runId: string): Promise<void> => {
    if (activeRunId.value && activeRunId.value !== runId) {
        releaseRun(activeRunId.value);
    }
    resetStreamingText();
    activeRunId.value = runId;
    drawerOpen.value = true;
    await subscribeRun(runId);
};

const closeDrawer = (): void => {
    drawerOpen.value = false;
    if (activeRunId.value) {
        releaseRun(activeRunId.value);
    }
};

const cancelRun = async (runId: string, reason?: string): Promise<void> => {
    const response = await fetch(
        `${agentRunsPath}/${runId}/cancel`,
        {
            method: 'POST',
            credentials: 'same-origin',
            headers: {
                Accept: 'application/json',
                'Content-Type': 'application/json',
                'X-CSRF-TOKEN': csrfToken(),
            },
            body: JSON.stringify({ reason }),
        },
    );
    if (response.ok) {
        await fetchRun(runId);
        await fetchEventsAfter(runId);
    }
};

const submitConsent = async (
    runId: string,
    stepId: string,
    toolCallId: string,
    approved: boolean,
): Promise<void> => {
    const draft = getConsentDraft(runId, toolCallId);
    try {
        const response = await fetch(`${agentRunsPath}/${runId}/consent`, {
            method: 'POST',
            credentials: 'same-origin',
            headers: {
                Accept: 'application/json',
                'Content-Type': 'application/json',
                'X-CSRF-TOKEN': csrfToken(),
            },
            body: JSON.stringify({
                step_id: stepId,
                approved,
                note: draft.note.trim() || null,
            }),
        });
        if (!response.ok) {
            const body = (await response.json()) as { message?: string };
            throw new Error(body.message || 'Could not record your choice.');
        }
        clearConsentDraft(runId, toolCallId);
        await fetchRun(runId);
        await fetchEventsAfter(runId);
        pollIntervals.set(runId, 500);
        scheduleAdaptivePoll(runId);
    } catch (error) {
        errorMessage.value = error instanceof Error ? error.message : 'Could not record your choice.';
    }
};

export function useAgentRunStore() {
    const activeRun = computed<AgentRunRecord | null>(() =>
        activeRunId.value ? (runs[activeRunId.value] ?? null) : null,
    );

    const activeEvents = computed<AgentRunEvent[]>(() =>
        activeRunId.value ? sortedEventsFor(activeRunId.value) : [],
    );

    return {
        runs,
        drawerOpen,
        activeRunId,
        activeRun,
        activeEvents,
        streamingText,
        loading,
        errorMessage,
        transport: realtimeTransport,
        openDrawer,
        closeDrawer,
        subscribeRun,
        releaseRun,
        fetchRun,
        fetchEventsAfter,
        cancelRun,
        submitConsent,
        getConsentDraft,
        setConsentNote,
        isTerminal,
    };
}
