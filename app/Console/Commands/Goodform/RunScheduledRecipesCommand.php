<?php

declare(strict_types=1);

namespace App\Console\Commands\Goodform;

use App\AgentNative\RecipeTriggerRunner;
use App\Models\AgentRecipe;
use Illuminate\Console\Command;

final class RunScheduledRecipesCommand extends Command
{
    protected $signature = 'goodform:run-recipes
        {--event=schedule_weekly : Trigger event type to evaluate}';

    protected $description = 'Run active event-driven Goodform agent recipes (strictly human-review gated).';

    public function handle(RecipeTriggerRunner $runner): int
    {
        $event = (string) $this->option('event');
        $cooldownCutoff = match ($event) {
            'schedule_weekly' => now()->subDays(7),
            'schedule_daily' => now()->subDay(),
            default => now()->subHour(),
        };

        $recipes = AgentRecipe::query()
            ->with(['workspace', 'creator'])
            ->where('active', true)
            ->where('require_human_review', true)
            ->where('trigger_event', $event)
            ->where(static function ($query) use ($cooldownCutoff): void {
                $query->whereNull('last_triggered_at')
                    ->orWhere('last_triggered_at', '<=', $cooldownCutoff);
            })
            ->orderBy('created_at')->limit(50)
            ->get();

        $dispatched = 0;

        foreach ($recipes as $recipe) {
            if ($recipe->workspace === null || $recipe->creator === null || ! $recipe->creator->can('update', $recipe->workspace)) {
                continue;
            }

            try {
                $runner->run($recipe, $recipe->creator, [
                    'source' => 'scheduler',
                    'trigger_event' => $event,
                ]);
            } catch (\Throwable $error) {
                report($error);

                continue;
            }
            $dispatched++;
        }

        $this->info("Dispatched {$dispatched} {$event} agent recipes.");

        return self::SUCCESS;
    }
}
