export interface InstagramHistoryStatus {
    status: string;
    last_attempt_at: string | null;
    last_checked_at: string | null;
    story_error: string | null;
    error: string | null;
    queued: boolean;
}
