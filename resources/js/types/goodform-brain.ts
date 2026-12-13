export type BrainStatus = 'prepared' | 'running' | 'complete' | 'failed';

export type BrainFormat =
    | 'video'
    | 'reel'
    | 'carousel'
    | 'story'
    | 'image'
    | 'tweet'
    | 'livestream'
    | 'ad'
    | 'collaboration';

export type BrainCandidateId = 'A' | 'B' | 'C';

export interface BrainEvidence {
    id: string;
    kind: 'creator_result' | 'trend' | 'brand_reference';
    platform: string;
    title?: string;
    excerpt?: string;
    observed_at: string | null;
    url?: string;
}

export interface BrainCandidate {
    id: BrainCandidateId;
    title: string;
    hook: string;
    audience_value: string;
    outline: string[];
    publishable_text: string;
    evidence_ids: string[];
    hypothesis: string;
    why_this_creator: string;
    production_plan: string;
    experiment: {
        change: string;
        primary_metric: string;
        window_hours: number;
        comparison: string;
        confounders: string[];
    };
    limitations: string[];
}

export type BrainScore =
    | 'grounding'
    | 'creator_fit'
    | 'originality'
    | 'execution_detail'
    | 'measurement'
    | 'voice';

export interface BrainFeedback {
    id: string;
    candidate_id: BrainCandidateId;
    notes: string;
    decision: 'keep' | 'revise' | 'reject';
    reuse: boolean;
    scores: Record<BrainScore, number>;
}

export interface BrainRun {
    id: string;
    status: BrainStatus;
    model: string;
    provider: string;
    brief_hash: string;
    expired: boolean;
    brand_profile_outdated: boolean;
    can_generate: boolean;
    brief: {
        channel_id: string | null;
        scope: string;
        brand_profile?: string;
        visual_reference?: { evidence_id: string; preview_url: string };
        evidence: BrainEvidence[];
        creator_memory: unknown[];
        creator_feedback: unknown[];
    };
    result: {
        candidates: BrainCandidate[];
        selected_id: BrainCandidateId;
        selection_reason: string;
        missing_data: string[];
    } | null;
    draft_ids: Partial<Record<BrainCandidateId, string>>;
    feedback: BrainFeedback[];
}
