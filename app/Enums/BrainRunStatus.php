<?php

declare(strict_types=1);

namespace App\Enums;

enum BrainRunStatus: string
{
    case Prepared = 'prepared';
    case Running = 'running';
    case Complete = 'complete';
    case Failed = 'failed';
}
