<?php

declare(strict_types=1);

use Capell\AgentDelivery\Http\Controllers\DiscoveryController;
use Capell\AgentDelivery\Http\Controllers\PageChunksController;
use Capell\AgentDelivery\Http\Controllers\PageIndexController;
use Capell\AgentDelivery\Http\Controllers\PageManifestController;
use Capell\AgentDelivery\Http\Middleware\EnforceAgentDeliveryAccess;
use Capell\AgentDelivery\Http\Middleware\EnsureAgentDeliveryIsOn;
use Illuminate\Support\Facades\Route;

$configuredMiddleware = static function (mixed $middleware): array {
    if (in_array($middleware, [null, false, ''], true)) {
        return [];
    }

    if (is_string($middleware)) {
        return [$middleware];
    }

    if (! is_array($middleware)) {
        return [];
    }

    return array_values(array_filter(
        $middleware,
        static fn (mixed $middlewareName): bool => is_string($middlewareName) && $middlewareName !== '',
    ));
};

$apiMiddleware = [
    // First, so a site with the addresses off answers 404 before any sign-in or rate limit.
    EnsureAgentDeliveryIsOn::class,
    ...$configuredMiddleware(config('capell-agent-delivery.middleware', ['api'])),
    // Authentication runs first: the access check reads the user it establishes.
    ...$configuredMiddleware(config('capell-agent-delivery.public_pages.auth_middleware')),
    EnforceAgentDeliveryAccess::class,
    ...$configuredMiddleware(config('capell-agent-delivery.public_pages.rate_limit_middleware')),
    ...$configuredMiddleware(config('capell-agent-delivery.public_pages.middleware', [])),
];

Route::middleware($apiMiddleware)
    ->prefix('api/capell/agent/v1')
    ->group(function (): void {
        Route::get('discovery', DiscoveryController::class)
            ->name('capell-agent-delivery.discovery');

        Route::get('pages', PageIndexController::class)
            ->name('capell-agent-delivery.pages.index');

        Route::get('pages/manifest', PageManifestController::class)
            ->name('capell-agent-delivery.pages.manifest');

        Route::get('pages/chunks', PageChunksController::class)
            ->name('capell-agent-delivery.pages.chunks');
    });
