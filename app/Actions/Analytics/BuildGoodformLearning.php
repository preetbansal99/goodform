<?php

declare(strict_types=1);

namespace App\Actions\Analytics;

use App\Enums\Analytics\PublicationContentType;
use App\Models\GoodformExperiment;
use App\Models\GoodformObservation;
use App\Models\Post;
use App\Models\Workspace;
use App\Support\PostApproval;
use Carbon\CarbonInterface;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Collection;

class BuildGoodformLearning
{
    /** @return list<array<string, mixed>> */
    public function baseline(Post $post, PublicationContentType $format, int $window, string $metric, CarbonInterface $before): array
    {
        $observations = GoodformObservation::query()
            ->where('window_hours', $window)
            ->where('observed_at', '<', $before)
            ->where('recorded_at', '<=', $before)
            ->whereHas('publication', fn (Builder $publications): Builder => $publications
                ->where('workspace_id', $post->workspace_id)
                ->where('social_account_id', $post->social_account_id)
                ->where('content_type', $format)
                ->where('provider_published_at', '<', $before)
                ->where(fn (Builder $other): Builder => $other->whereNull('post_id')->orWhere('post_id', '!=', $post->id))
                ->available())
            ->with('publication')
            ->latest('observed_at')
            ->limit(600)
            ->get()
            ->filter(fn (GoodformObservation $observation): bool => $this->value($observation, $metric) !== null)
            ->sortBy('distance_seconds')
            ->unique('publication_id')
            ->take(60);

        return $observations->map(fn (GoodformObservation $observation): array => [
            'publication_id' => $observation->publication_id,
            'title' => $observation->publication->excerpt,
            'observed_at' => $observation->observed_at->toIso8601String(),
            'value' => $this->value($observation, $metric),
            'measurements' => $observation->measurements,
        ])->values()->all();
    }

    /** @return list<array<string, mixed>> */
    public function report(Workspace $workspace): array
    {
        $experiments = GoodformExperiment::query()
            ->where('workspace_id', $workspace->id)
            ->with('post')
            ->latest()
            ->limit(50)
            ->get();

        return $this->evaluateAll($experiments, $workspace->id)->all();
    }

    /** @return list<array<string, mixed>> */
    public function memory(string $workspaceId, string $channelId, PublicationContentType $contentType): array
    {
        $experiments = GoodformExperiment::query()
            ->where('workspace_id', $workspaceId)
            ->where('social_account_id', $channelId)
            ->where('format', $contentType->value)
            ->where('retrospective', false)
            ->with('post')
            ->latest()
            ->limit(24)
            ->get();

        return $this->evaluateAll($experiments, $workspaceId)
            ->filter(fn (array $experiment): bool => $experiment['lift_percent'] !== null)
            ->take(6)
            ->map(fn (array $experiment): array => [
                'title' => $experiment['title'],
                'factor' => $experiment['factor'],
                'metric' => $experiment['metric'],
                'window_hours' => $experiment['window_hours'],
                'target_lift' => $experiment['target_lift'],
                'lift_percent' => $experiment['lift_percent'],
                'status' => $experiment['status'],
                'baseline_count' => $experiment['baseline_count'],
            ])->values()->all();
    }

    /** @param Collection<int, GoodformExperiment> $experiments */
    private function evaluateAll(Collection $experiments, string $workspaceId): Collection
    {
        $outcomes = GoodformObservation::query()
            ->whereHas('publication', fn (Builder $publications): Builder => $publications
                ->where('workspace_id', $workspaceId)
                ->whereIn('post_id', $experiments->pluck('post_id')->all()))
            ->with('publication')
            ->orderBy('distance_seconds')
            ->oldest('observed_at')
            ->get()
            ->groupBy('publication.post_id');

        return $experiments->map(fn (GoodformExperiment $experiment): array => $this->evaluate(
            $experiment, $outcomes->get($experiment->post_id, collect()),
        ));
    }

    /** @return array<string, mixed> */
    private function evaluate(GoodformExperiment $experiment, Collection $outcomes): array
    {
        $post = $experiment->post;
        $baseline = $experiment->baseline;
        $median = collect($baseline)->median('value');
        $report = [
            'id' => $experiment->id,
            'post_id' => $experiment->post_id,
            'review_revision' => $experiment->review_revision,
            'title' => $experiment->title,
            'factor' => $experiment->factor,
            'hypothesis' => $experiment->hypothesis,
            'metric' => $experiment->metric,
            'window_hours' => $experiment->window_hours,
            'target_lift' => $experiment->target_lift,
            'retrospective' => $experiment->retrospective,
            'baseline_count' => count($baseline),
            'baseline_value' => $median,
            'baseline' => $baseline,
            'observed_value' => null,
            'observed_at' => null,
            'lift_percent' => null,
            'supporting_signals' => [],
            'checkpoints' => [],
        ];

        if (! PostApproval::hasApproval($post) || $post->review_revision !== $experiment->review_revision
            || ! hash_equals($experiment->content_hash, PostApproval::digest($post))) {
            return [...$report, 'status' => 'revision_changed'];
        }

        if (! $post->publish_status->wentOut()) {
            return [...$report, 'status' => 'planned'];
        }

        foreach (GoodformObservation::WINDOWS as $hours) {
            $reading = $outcomes->first(fn (GoodformObservation $row): bool => $row->window_hours === $hours
                && $row->publication->social_account_id === $experiment->social_account_id
                && $row->publication->content_type->value === $experiment->format
                && $this->value($row, $experiment->metric) !== null);
            $report['checkpoints'][] = ['hours' => $hours, 'value' => $reading ? $this->value($reading, $experiment->metric) : null];
        }

        if (count($baseline) < 3 || $median <= 0) {
            return [...$report, 'status' => 'insufficient'];
        }

        $observation = $outcomes->first(fn (GoodformObservation $observation): bool => $observation->window_hours === $experiment->window_hours
            && $observation->publication->social_account_id === $experiment->social_account_id
            && $observation->publication->content_type->value === $experiment->format
            && $this->value($observation, $experiment->metric) !== null);

        if ($observation === null) {
            return [...$report, 'status' => 'awaiting'];
        }

        $observed = $this->value($observation, $experiment->metric);
        $lift = 100 * ($observed / $median - 1);

        return [
            ...$report,
            'status' => $lift >= $experiment->target_lift ? 'above_target' : 'below_target',
            'observed_value' => $observed,
            'observed_at' => $observation->observed_at->toIso8601String(),
            'lift_percent' => round($lift, 1),
            'supporting_signals' => $this->supportingSignals($observation, $baseline, $experiment->metric),
        ];
    }

    private function value(GoodformObservation $observation, string $metric): int|float|null
    {
        return data_get($observation->measurements, $metric);
    }

    private function supportingSignals(GoodformObservation $observation, array $baseline, string $primary): array
    {
        $signals = [];

        foreach (array_keys(GoodformExperiment::METRICS) as $metric) {
            $observed = $this->value($observation, $metric);
            $samples = collect($baseline)->pluck("measurements.{$metric}")->filter(fn (mixed $value): bool => $value !== null);

            if ($metric !== $primary && $observed !== null && $samples->count() >= 3) {
                $signals[] = [
                    'metric' => $metric,
                    'observed' => $observed,
                    'baseline' => $samples->median(),
                    'count' => $samples->count(),
                ];
            }
        }

        return $signals;
    }
}
