<?php

declare(strict_types=1);

use App\Http\Controllers\Api\AgentNative\A2aController;
use App\Http\Controllers\WellKnownController;
use Illuminate\Support\Facades\Route;

Route::get('.well-known/agent.json', [A2aController::class, 'agentCard'])
    ->withoutMiddleware('web')
    ->name('well-known.agent-card');

$wellKnownFiles = config()->collection('trypost.well_known')->keys();

if ($wellKnownFiles->isNotEmpty()) {
    Route::get('.well-known/{file}', WellKnownController::class)
        ->whereIn('file', $wellKnownFiles->all())
        ->withoutMiddleware('web')
        ->name('well-known');
}
