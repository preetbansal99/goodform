<?php

declare(strict_types=1);

namespace App\Actions\Analytics;

use App\Actions\Goodform\BuildInstagramAudience;
use App\Enums\SocialAccount\GatedFeature;
use App\Exceptions\Analytics\AnalyticsCollectionException;
use App\Models\SocialAccount;
use App\Support\Analytics\AnalyticsAccessToken;
use App\Support\Analytics\MetaAnalyticsResponse;
use Carbon\CarbonImmutable;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;

final class RefreshInstagramAudience
{
    public function execute(SocialAccount $channel, bool $manual = false): void
    {
        Cache::lock("instagram:audience:{$channel->id}", 90)->get(function () use ($channel, $manual): void {
            $account = BuildInstagramAudience::channels($channel->workspace)->whereKey($channel->id)->first();
            if ($account === null || ! $account->workspace->account->hasAppAccess()) {
                return;
            }

            $now = CarbonImmutable::now('UTC');
            $previous = BuildInstagramAudience::snapshot($account);
            $nextCheck = data_get($previous, $manual ? 'retry_at' : 'next_check_at');
            if ($nextCheck && $now->lessThan(CarbonImmutable::parse($nextCheck))) {
                return;
            }

            $groups = [];
            $retryAt = $now->addMinutes(15);
            foreach (['country', 'age'] as $dimension) {
                $group = data_get($previous, "groups.{$dimension}", []);
                try {
                    AnalyticsCollectionException::unlessPermitted($account, GatedFeature::PostInsights);
                    $groups[$dimension] = $this->collect($account, $dimension, $now);
                } catch (AnalyticsCollectionException|ConnectionException $exception) {
                    $status = $exception instanceof AnalyticsCollectionException ? $exception->category : 'transient';
                    $groups[$dimension] = ['status' => $status];
                    if (in_array($status, ['transient', 'rate_limited'], true) && filled(data_get($group, 'observed_at'))) {
                        $groups[$dimension] += ['observed_at' => $group['observed_at'], 'values' => $group['values']];
                    }
                    if ($exception instanceof AnalyticsCollectionException && $exception->retryAt?->greaterThan($retryAt)) {
                        $retryAt = $exception->retryAt;
                    }
                    if (in_array($status, ['rate_limited', 'authentication', 'permission', 'transient'], true)) {
                        if ($dimension === 'country') {
                            $groups['age'] = ['status' => $status];
                            $priorAge = data_get($previous, 'groups.age', []);
                            if (in_array($status, ['rate_limited', 'transient'], true) && filled(data_get($priorAge, 'observed_at'))) {
                                $groups['age'] += ['observed_at' => $priorAge['observed_at'], 'values' => $priorAge['values']];
                            }
                        }
                        break;
                    }
                }
            }

            $retry = collect($groups)->contains(fn (array $g): bool => in_array($g['status'], ['rate_limited', 'transient'], true));
            $snapshot = [
                'identity' => $account->platform_user_id, 'checked_at' => $now->toIso8601String(),
                'retry_at' => $retryAt->toIso8601String(),
                'next_check_at' => ($retry ? $retryAt : $now->addDay())->toIso8601String(), 'groups' => $groups,
            ];
            BuildInstagramAudience::channels($channel->workspace)->whereKey($account->id)
                ->where('platform_user_id', $account->platform_user_id)->toBase()
                ->update(['goodform_audience_insights' => json_encode($snapshot, JSON_THROW_ON_ERROR)]);
        });
    }

    /** @return array<string, mixed> */
    private function collect(SocialAccount $account, string $dimension, CarbonImmutable $now): array
    {
        $response = Http::acceptJson()->withToken(AnalyticsAccessToken::for($account))->timeout(7)
            ->get("{$account->graphApiUrl()}/{$account->platform_user_id}/insights", [
                'metric' => 'follower_demographics', 'period' => 'lifetime', 'metric_type' => 'total_value',
                'timeframe' => 'this_month', 'breakdown' => $dimension,
            ]);
        if ((int) $response->json('error.code') === 3006) {
            return ['status' => 'ineligible'];
        }
        MetaAnalyticsResponse::successful($response, 'Instagram audience demographics');

        $metric = collect($response->json('data', []))->firstWhere('name', 'follower_demographics');
        $breakdown = collect(data_get($metric, 'total_value.breakdowns', []))->firstWhere('dimension_keys', [$dimension]);
        $values = collect(data_get($breakdown, 'results', []))
            ->filter(fn (array $row): bool => is_string(data_get($row, 'dimension_values.0'))
                && filled(data_get($row, 'dimension_values.0')) && is_numeric(data_get($row, 'value')) && data_get($row, 'value') >= 0)
            ->map(fn (array $row): array => ['label' => $row['dimension_values'][0], 'count' => (int) $row['value']])
            ->sortByDesc('count')->take(10)->values()->all();

        return $values === [] ? ['status' => 'no_data'] : [
            'status' => 'available', 'observed_at' => $now->toIso8601String(), 'values' => $values,
        ];
    }
}
