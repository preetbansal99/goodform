<?php

declare(strict_types=1);

namespace App\Jobs;

use App\Actions\Goodform\PublicTrendDesk;
use Illuminate\Contracts\Queue\ShouldBeUnique;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;

final class RefreshGoodformPublicTrends implements ShouldBeUnique, ShouldQueue
{
    use Queueable;

    public int $tries = 1;

    public int $timeout = 120;

    public int $uniqueFor = 900;

    public function handle(PublicTrendDesk $desk): void
    {
        $desk->refresh();
    }
}
