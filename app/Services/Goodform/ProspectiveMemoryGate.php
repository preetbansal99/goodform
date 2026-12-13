<?php

declare(strict_types=1);

namespace App\Services\Goodform;

use Illuminate\Validation\ValidationException;

/**
 * Write-gate for workspace prospective learning memory.
 * Rejects retrospective or low-sample (N < 3) entries and requires
 * provenance (source_experiment_id), confidence_score, and ttl_days.
 */
final class ProspectiveMemoryGate
{
    public const int MIN_SAMPLE_SIZE = 3;

    public const float MIN_CONFIDENCE = 0.5;

    public const int MAX_TTL_DAYS = 180;

    /**
     * @param  array<string, mixed>  $entry
     * @return array{
     *     source_experiment_id: string,
     *     sample_size: int,
     *     confidence_score: float,
     *     ttl_days: int,
     *     trimmed_mean_lift: float|null,
     *     retrospective: false
     * }
     */
    public static function validate(array $entry): array
    {
        if ((bool) ($entry['retrospective'] ?? false) === true) {
            throw ValidationException::withMessages([
                'retrospective' => 'Retrospective experiments cannot be written to prospective learning memory.',
            ]);
        }

        $sourceExperimentId = is_string($entry['source_experiment_id'] ?? null)
            ? trim($entry['source_experiment_id'])
            : '';

        if ($sourceExperimentId === '') {
            throw ValidationException::withMessages([
                'source_experiment_id' => 'Prospective memory entries require a source_experiment_id.',
            ]);
        }

        $sampleSize = (int) ($entry['sample_size'] ?? 0);
        if ($sampleSize < self::MIN_SAMPLE_SIZE) {
            throw ValidationException::withMessages([
                'sample_size' => sprintf('Prospective memory requires at least N >= %d verified observations.', self::MIN_SAMPLE_SIZE),
            ]);
        }

        $confidence = isset($entry['confidence_score']) ? (float) $entry['confidence_score'] : -1.0;
        if ($confidence < self::MIN_CONFIDENCE || $confidence > 1.0) {
            throw ValidationException::withMessages([
                'confidence_score' => sprintf('Confidence score must be between %.2f and 1.00.', self::MIN_CONFIDENCE),
            ]);
        }

        $ttlDays = (int) ($entry['ttl_days'] ?? 0);
        if ($ttlDays < 1 || $ttlDays > self::MAX_TTL_DAYS) {
            throw ValidationException::withMessages([
                'ttl_days' => sprintf('TTL must be between 1 and %d days.', self::MAX_TTL_DAYS),
            ]);
        }

        return [
            'source_experiment_id' => $sourceExperimentId,
            'sample_size' => $sampleSize,
            'confidence_score' => $confidence,
            'ttl_days' => $ttlDays,
            'trimmed_mean_lift' => isset($entry['trimmed_mean_lift']) ? (float) $entry['trimmed_mean_lift'] : null,
            'retrospective' => false,
        ];
    }
}
