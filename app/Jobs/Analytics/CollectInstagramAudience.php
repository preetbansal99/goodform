<?php

declare(strict_types=1);

namespace App\Jobs\Analytics;

use App\Actions\Analytics\RefreshInstagramAudience;
use App\Models\SocialAccount;
use Illuminate\Contracts\Queue\ShouldBeUnique;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;

final class CollectInstagramAudience implements ShouldBeUnique, ShouldQueue
{
    use Queueable;

    public int $uniqueFor = 300;

    public function __construct(public string $workspaceId, public string $accountId)
    {
        $this->onQueue('analytics');
    }

    public function uniqueId(): string
    {
        return "{$this->workspaceId}:{$this->accountId}";
    }

    public function handle(RefreshInstagramAudience $refresh): void
    {
        $channel = SocialAccount::query()->connected()->where('workspace_id', $this->workspaceId)->find($this->accountId);
        if ($channel !== null) {
            $refresh->execute($channel);
        }
    }
}
