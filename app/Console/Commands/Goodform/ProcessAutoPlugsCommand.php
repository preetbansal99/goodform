<?php

declare(strict_types=1);

namespace App\Console\Commands\Goodform;

use App\Actions\Goodform\EvaluateAutoPlugs;
use App\Models\PostAutoPlug;
use Illuminate\Console\Command;

final class ProcessAutoPlugsCommand extends Command
{
    protected $signature = 'goodform:process-auto-plugs
        {--dry-run : Evaluate without mutating pending auto-plug status}';

    protected $description = 'Evaluate pending scheduled first comments and milestone auto-plugs on published posts.';

    public function handle(EvaluateAutoPlugs $evaluator): int
    {
        $dryRun = (bool) $this->option('dry-run');
        $plugs = PostAutoPlug::query()
            ->with('post')
            ->where('enabled', true)
            ->where('status', 'pending')
            ->whereHas('post', static fn ($q) => $q->whereNotNull('published_at'))
            ->limit(200)
            ->get();

        $triggered = 0;

        foreach ($plugs->groupBy('post_id') as $postPlugs) {
            $post = $postPlugs->first()?->post;
            if ($post === null) {
                continue;
            }

            $metrics = is_array($post->meta['latest_metrics'] ?? null) ? $post->meta['latest_metrics'] : [];
            $evaluations = $evaluator->evaluate($post, $metrics);

            foreach ($evaluations as $eval) {
                if (! $eval['should_trigger']) {
                    continue;
                }

                $triggered++;
                if (! $dryRun) {
                    PostAutoPlug::query()
                        ->where('id', $eval['id'])
                        ->where('status', 'pending')
                        ->update([
                            'status' => 'triggered',
                            'triggered_at' => now(),
                        ]);
                }
            }
        }

        $this->info("Evaluated {$plugs->count()} pending auto-plugs; {$triggered} ready to fire.");

        return self::SUCCESS;
    }
}
