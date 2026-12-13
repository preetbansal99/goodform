<?php

declare(strict_types=1);

namespace App\Providers;

use App\AgentNative\ActionRegistry;
use App\AgentNative\Contracts\AgentNativeAction;
use Illuminate\Contracts\Foundation\Application;
use Illuminate\Support\ServiceProvider;

final class AgentNativeServiceProvider extends ServiceProvider
{
    /**
     * @var list<class-string<AgentNativeAction>>
     */
    private const array ACTIONS = [
        \App\AgentNative\Actions\GetBrandProfileAction::class,
        \App\AgentNative\Actions\UpdateBrandProfileAction::class,
        \App\AgentNative\Actions\SearchTrendsAction::class,
        \App\AgentNative\Actions\GetLearningJournalAction::class,
        \App\AgentNative\Actions\GetAudienceInsightsAction::class,
        \App\AgentNative\Actions\RequestHumanReviewAction::class,
        \App\AgentNative\Actions\ConfigureAutoPlugAction::class,
        \App\AgentNative\Actions\ExtractBrandProfileAction::class,
        \App\AgentNative\Actions\GenerateCarouselDeckAction::class,
        \App\AgentNative\Actions\CreateAgentRecipeAction::class,
        \App\AgentNative\Actions\GetBestTimeHeatmapAction::class,
    ];

    public function register(): void
    {
        $this->app->singleton(ActionRegistry::class, function (Application $app): ActionRegistry {
            $registry = new ActionRegistry();

            foreach (self::ACTIONS as $actionClass) {
                if (class_exists($actionClass)) {
                    $registry->register($app->make($actionClass));
                }
            }

            return $registry;
        });
    }
}
