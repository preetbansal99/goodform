<?php

declare(strict_types=1);

namespace App\Services\Goodform;

use App\Actions\Goodform\BrandProfile;
use App\Exceptions\Ai\StaleContextException;
use App\Models\AgentRun;
use App\Models\Workspace;
use Illuminate\Validation\ValidationException;

/**
 * Enforces frozen-context preconditions on mutating agent tools and delayed resumes,
 * plus server-side evidence_ids verification against frozen brief evidence maps.
 */
final class ContextPreconditionGuard
{
    public const int DELAYED_RESUME_MINUTES = 15;

    /**
     * Assert that the workspace brand profile hash (and optional brief/config hashes)
     * still match the snapshot captured when the run started. Throws 409 STALE_CONTEXT on drift.
     *
     * @throws StaleContextException
     */
    public static function assertFresh(
        Workspace $workspace,
        ?string $expectedBrandHash = null,
        ?string $expectedBriefHash = null,
        ?string $actualBriefHash = null,
        ?string $expectedConfigHash = null,
        ?string $actualConfigHash = null,
    ): void {
        if ($expectedBrandHash !== null) {
            $currentHash = BrandProfile::read($workspace)['hash'];
            if ($currentHash === null || ! hash_equals($expectedBrandHash, $currentHash)) {
                throw new StaleContextException(
                    'STALE_CONTEXT',
                    'Workspace brand profile changed since this run started. Rehydrate context before mutating.',
                );
            }
        }

        if ($expectedBriefHash !== null && $actualBriefHash !== null && ! hash_equals($expectedBriefHash, $actualBriefHash)) {
            throw new StaleContextException('STALE_CONTEXT', 'Brief context hash mismatch.');
        }

        if ($expectedConfigHash !== null && $actualConfigHash !== null && ! hash_equals($expectedConfigHash, $actualConfigHash)) {
            throw new StaleContextException('STALE_CONTEXT', 'Model configuration changed since this run started.');
        }
    }

    /**
     * Determine whether a paused or delayed run must rehydrate workspace context before resuming.
     */
    public static function requiresRehydration(AgentRun $run, Workspace $workspace): bool
    {
        $currentHash = BrandProfile::read($workspace)['hash'];
        if ($run->brand_profile_hash !== null && ($currentHash === null || ! hash_equals($run->brand_profile_hash, $currentHash))) {
            return true;
        }

        if ($run->last_heartbeat_at !== null && $run->last_heartbeat_at->addMinutes(self::DELAYED_RESUME_MINUTES)->isPast()) {
            return true;
        }

        return false;
    }

    /**
     * Validate that every cited evidence_id exists in the frozen brief evidence map
     * and belongs to the allowed channel scope (throws 422 INVALID_EVIDENCE_ID).
     *
     * @param  list<string>  $citedEvidenceIds
     * @param  array<string, array{channel_id?: string|null}>  $frozenEvidenceMap
     */
    public static function assertValidEvidenceIds(
        array $citedEvidenceIds,
        array $frozenEvidenceMap,
        ?string $expectedChannelId = null,
    ): void {
        $invalid = [];

        foreach ($citedEvidenceIds as $evidenceId) {
            if (! array_key_exists($evidenceId, $frozenEvidenceMap)) {
                $invalid[] = $evidenceId;

                continue;
            }

            $entryChannel = $frozenEvidenceMap[$evidenceId]['channel_id'] ?? null;
            if ($expectedChannelId !== null && $entryChannel !== null && $entryChannel !== $expectedChannelId) {
                $invalid[] = $evidenceId;
            }
        }

        if ($invalid !== []) {
            throw ValidationException::withMessages([
                'evidence_ids' => 'INVALID_EVIDENCE_ID: Unknown or out-of-scope evidence IDs: '.implode(', ', $invalid),
            ]);
        }
    }
}
