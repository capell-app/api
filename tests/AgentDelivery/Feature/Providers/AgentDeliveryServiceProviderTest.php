<?php

declare(strict_types=1);

use Capell\AgentDelivery\Health\AgentDeliveryHealthCheck;
use Capell\AgentDelivery\Tests\AgentDeliveryTestCase;
use Capell\Core\Data\Diagnostics\DoctorCheckResultData;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\Facades\Route;

uses(AgentDeliveryTestCase::class);

it('loads host-configurable public middleware defaults', function (): void {
    expect(config('capell-agent-delivery.middleware'))->toBe(['api'])
        ->and(config('capell-agent-delivery.public_pages.auth_middleware'))->toBeNull()
        ->and(config('capell-agent-delivery.public_pages.chunk_max_recommended_chunks'))->toBe(40)
        ->and(config('capell-agent-delivery.public_pages.rate_limit_middleware'))->toBe('throttle:capell-agent-delivery')
        ->and(config('capell-agent-delivery.public_pages.rate_limit_per_minute'))->toBe(60)
        ->and(config('capell-agent-delivery.public_pages.max_candidate_sites'))->toBe(50)
        ->and(config('capell-agent-delivery.public_pages.middleware'))->toBe([]);
});

it('registers the documented rate limiter', function (): void {
    $limiter = RateLimiter::limiter('capell-agent-delivery');

    throw_unless($limiter instanceof Closure, RuntimeException::class, 'Expected agent delivery rate limiter to be registered.');

    $limits = $limiter(Request::create('/api/capell/agent/v1/pages/manifest'));

    expect($limits->maxAttempts)->toBe(60);
});

it('applies the documented rate limiter to public endpoints by default', function (): void {
    $route = Route::getRoutes()->getByName('capell-agent-delivery.pages.manifest');

    expect($route)->not->toBeNull()
        ->and($route?->gatherMiddleware())->toContain('throttle:capell-agent-delivery');
});

it('reports actionable package health diagnostics', function (): void {
    $results = AgentDeliveryHealthCheck::runDiagnostics();

    expect($results)->toHaveCount(7)
        ->and($results->every(fn (DoctorCheckResultData $result): bool => $result->passed))->toBeTrue()
        ->and(AgentDeliveryHealthCheck::passed())->toBeTrue()
        ->and($results->pluck('id')->all())->toBe([
            'legacy.agent.delivery.public.routes',
            'legacy.agent.delivery.rate.limiting',
            'legacy.agent.delivery.json.response.headers',
            'legacy.agent.delivery.chunk.budget.configuration',
            'legacy.agent.delivery.contributor.registry',
            'legacy.agent.delivery.access.configuration',
            'legacy.agent.delivery.site.discovery.coverage',
        ]);
});

it('reports invalid chunk budget configuration', function (): void {
    config()->set('capell-agent-delivery.public_pages.chunk_target_words', 10);
    config()->set('capell-agent-delivery.public_pages.chunk_overlap_words', 10);
    config()->set('capell-agent-delivery.public_pages.chunk_max_recommended_chunks', 0);

    $result = (new AgentDeliveryHealthCheck)->chunkBudgetConfigurationCheck();

    expect($result->passed)->toBeFalse()
        ->and($result->label)->toStartWith('Agent Delivery: ')->toContain('response')
        ->and($result->message)->toContain('invalid')
        ->and($result->remediation)->toContain('chunk_target_words');
});
