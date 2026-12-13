<?php

declare(strict_types=1);

use App\Providers\AgentNativeServiceProvider;
use App\Providers\AppServiceProvider;
use App\Providers\HorizonServiceProvider;
use App\Providers\PassportServiceProvider;

return [
    AppServiceProvider::class,
    AgentNativeServiceProvider::class,
    HorizonServiceProvider::class,
    PassportServiceProvider::class,
];
