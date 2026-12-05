<?php

declare(strict_types=1);

use Illuminate\Support\Facades\Route;

Route::view('privacy', 'goodform.legal', ['document' => 'privacy'])->name('goodform.legal.privacy');
Route::view('terms', 'goodform.legal', ['document' => 'terms'])->name('goodform.legal.terms');
Route::view('help', 'goodform.legal', ['document' => 'help'])->name('goodform.help');

require __DIR__.'/webhook.php';
require __DIR__.'/well-known.php';
require __DIR__.'/auth.php';
require __DIR__.'/app.php';
