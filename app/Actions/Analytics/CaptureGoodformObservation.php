<?php

declare(strict_types=1);

namespace App\Actions\Analytics;

use App\Dto\Analytics\PublicationMetricObservation;
use App\Enums\Analytics\MetricAvailability;
use App\Enums\Analytics\MetricKey;
use App\Enums\Analytics\MetricTimeBasis;
use App\Models\AnalyticsPublication;
use App\Models\GoodformObservation;
use Carbon\CarbonImmutable;

class CaptureGoodformObservation
{
    public function handle(AnalyticsPublication $publication, PublicationMetricObservation $observation): void
    {
        if ($publication->provider_published_at === null) {
            return;
        }

        $collectedAt = $observation->collectedAt ?? CarbonImmutable::now();
        $observedAt = $observation->providerObservedAt ?? $collectedAt;
        $age = $publication->provider_published_at->diffInSeconds($observedAt);

        foreach (GoodformObservation::WINDOWS as $window) {
            $distance = abs($age - $window * 3600);

            if ($distance <= 3600) {
                $this->capture($publication, $observation, $observedAt, $window, (int) $distance);

                return;
            }
        }
    }

    private function capture(
        AnalyticsPublication $publication,
        PublicationMetricObservation $observation,
        CarbonImmutable $observedAt,
        int $window,
        int $distance,
    ): void {
        $values = [];

        foreach ($observation->metrics as $metric) {
            if ($metric->availability === MetricAvailability::Available
                && $metric->timeBasis === MetricTimeBasis::Lifetime
                && $metric->value !== null && is_finite((float) $metric->value) && $metric->value >= 0) {
                $values[$metric->key->value] = $metric->value;
            }
        }

        $views = $values[MetricKey::Views->value] ?? null;
        $reactions = $values[MetricKey::Reactions->value] ?? null;
        $comments = $values[MetricKey::Comments->value] ?? null;
        $engagement = null;

        if ($views > 0 && $reactions !== null && $comments !== null) {
            $engagement = 100 * ($reactions + $comments) / $views;
        }

        $measurements = array_filter([
            'views' => $views,
            'engagement_rate' => $engagement,
            'retention' => $values[MetricKey::AveragePercentageViewed->value] ?? null,
        ], static fn (mixed $value): bool => $value !== null);

        if ($measurements === []) {
            return;
        }

        GoodformObservation::query()->insertOrIgnore([
            'publication_id' => $publication->id,
            'window_hours' => $window,
            'distance_seconds' => $distance,
            'observed_at' => $observedAt,
            'recorded_at' => now(),
            'measurements' => json_encode($measurements, JSON_THROW_ON_ERROR),
        ]);
    }
}
