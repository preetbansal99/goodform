<?php

declare(strict_types=1);

namespace App\Actions\Analytics;

final class EvaluateLearningCohort
{
    /**
     * Evaluate a prospective experiment cohort against baseline metrics and return lift verdict.
     *
     * @param  list<float|int>  $baselineValues
     * @param  list<float|int>  $cohortValues
     * @return array{
     *   baseline_mean: float,
     *   cohort_mean: float,
     *   lift_percent: float,
     *   target_lift_percent: float,
     *   sample_size: int,
     *   verdict: string
     * }
     */
    public function evaluate(array $baselineValues, array $cohortValues, float $targetLiftPercent = 15.0): array
    {
        $baselineMean = $baselineValues !== [] ? array_sum($baselineValues) / count($baselineValues) : 0.0;
        $cohortMean = $cohortValues !== [] ? array_sum($cohortValues) / count($cohortValues) : 0.0;

        $lift = $baselineMean > 0.0
            ? (($cohortMean - $baselineMean) / $baselineMean) * 100.0
            : 0.0;

        $verdict = match (true) {
            count($cohortValues) < 3 => 'insufficient_sample',
            $lift >= $targetLiftPercent => 'validated_win',
            $lift <= -$targetLiftPercent => 'regression',
            default => 'inconclusive',
        };

        return [
            'baseline_mean' => round($baselineMean, 3),
            'cohort_mean' => round($cohortMean, 3),
            'lift_percent' => round($lift, 2),
            'target_lift_percent' => round($targetLiftPercent, 2),
            'sample_size' => count($cohortValues),
            'verdict' => $verdict,
        ];
    }
}
