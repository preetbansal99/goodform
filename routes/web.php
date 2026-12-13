<?php

declare(strict_types=1);

use App\Http\Controllers\App\GoodformPublicController;
use Illuminate\Support\Facades\Route;

Route::view('privacy', 'goodform.legal', ['document' => 'privacy'])->name('goodform.legal.privacy');
Route::view('terms', 'goodform.legal', ['document' => 'terms'])->name('goodform.legal.terms');
Route::view('help', 'goodform.legal', ['document' => 'help'])->name('goodform.help');

// Public passwordless Goodform web pages (client approval, live analytics report, 1-click OAuth re-auth)
Route::get('review/{token}', [GoodformPublicController::class, 'review'])
    ->middleware('throttle:60,1')
    ->name('goodform.public.review');
Route::get('reports/{token}', [GoodformPublicController::class, 'report'])
    ->middleware('throttle:60,1')
    ->name('goodform.public.report');
Route::get('reauth/{token}', [GoodformPublicController::class, 'reauth'])
    ->middleware('throttle:60,1')
    ->name('goodform.public.reauth');

require __DIR__.'/webhook.php';
require __DIR__.'/well-known.php';
require __DIR__.'/auth.php';
require __DIR__.'/app.php';
