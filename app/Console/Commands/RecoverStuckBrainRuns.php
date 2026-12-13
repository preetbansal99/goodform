<?php

declare(strict_types=1);

namespace App\Console\Commands;

use App\Enums\BrainRunStatus;
use App\Models\GoodformBrainRun;
use Illuminate\Console\Command;

class RecoverStuckBrainRuns extends Command
{
    protected $signature = 'goodform:recover-stuck-brain-runs
        {--minutes=10 : Minutes before a running Brain Studio run is marked failed}';

    protected $description = 'Recover Goodform Brain Studio runs stuck in running status after worker crashes or timeouts.';

    public function handle(): int
    {
        $cutoff = now()->subMinutes(max(1, (int) $this->option('minutes')));

        $recovered = GoodformBrainRun::query()
            ->where('status', BrainRunStatus::Running->value)
            ->where('updated_at', '<=', $cutoff)
            ->update([
                'status' => BrainRunStatus::Failed->value,
                'updated_at' => now(),
            ]);

        $this->info("Recovered {$recovered} stuck Brain Studio run(s).");

        return self::SUCCESS;
    }
}
