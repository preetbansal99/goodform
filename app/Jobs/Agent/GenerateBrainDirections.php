<?php

declare(strict_types=1);

namespace App\Jobs\Agent;

use App\Actions\Goodform\GoodformBrain;
use App\Enums\BrainRunStatus;
use App\Models\GoodformBrainRun;
use App\Models\User;
use App\Models\Workspace;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\ValidationException;

final class GenerateBrainDirections implements ShouldQueue
{
    use Dispatchable, Queueable;

    public int $tries = 1;

    public int $timeout = 180;

    public function __construct(public readonly string $runId)
    {
        $this->onConnection('database_agents')->onQueue('agents')->afterCommit();
    }

    public function handle(): void
    {
        $run = GoodformBrainRun::query()->find($this->runId);
        if (! $run || $run->status !== BrainRunStatus::Running || ! $run->consented_at) {
            return;
        }
        $workspace = Workspace::query()->findOrFail($run->workspace_id);
        $author = User::query()->findOrFail($run->user_id);
        Gate::forUser($author)->authorize('view', $workspace);
        $config = GoodformBrain::provider($workspace->id, $author->id);
        if (! $config['configured'] || ! hash_equals($run->configuration_hash, $config['hash']) || $run->hasOutdatedBrandProfile($workspace) || $run->isExpired()) {
            $this->failed();

            return;
        }
        try {
            GoodformBrain::finishGeneration($run, $config);
        } catch (ValidationException) {
            // Provider failure is already recorded on the run. Never charge for a retry.
        }
    }

    public function failed(): void
    {
        GoodformBrainRun::query()->whereKey($this->runId)->where('status', BrainRunStatus::Running)->update(['status' => BrainRunStatus::Failed->value]);
    }
}
