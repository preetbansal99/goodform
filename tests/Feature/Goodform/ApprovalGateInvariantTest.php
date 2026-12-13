<?php

declare(strict_types=1);

use App\Mcp\Servers\GoodformIntelligenceServer;
use App\Mcp\Tools\Goodform\RequestHumanReviewTool;
use App\Mcp\Tools\Post\ApprovePostTool;
use App\Mcp\Tools\Post\RejectPostTool;
use Illuminate\Support\Facades\Route;

it('enforces the human-approval gate invariant across MCP servers and v1 Goodform REST routes', function () {
    $reflection = new ReflectionClass(GoodformIntelligenceServer::class);
    $defaults = $reflection->getDefaultProperties();

    expect($defaults['tools'])
        ->toContain(RequestHumanReviewTool::class)
        ->not->toContain(ApprovePostTool::class)
        ->not->toContain(RejectPostTool::class);

    $v1GoodformRoutes = collect(Route::getRoutes()->getRoutes())
        ->filter(fn ($route): bool => str_starts_with($route->uri(), 'api/v1/goodform/'))
        ->map(fn ($route): string => $route->uri())
        ->values()
        ->all();

    foreach ($v1GoodformRoutes as $uri) {
        expect($uri)
            ->not->toContain('/approve')
            ->not->toContain('/reject')
            ->not->toContain('/publish');
    }

    expect($v1GoodformRoutes)->toContain('api/v1/goodform/posts/{post}/request-review');
});
