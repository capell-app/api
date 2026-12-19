<?php

declare(strict_types=1);

use Capell\AgentDelivery\Contracts\AgentDeliveryChunkContributor;
use Capell\AgentDelivery\Contracts\AgentDeliveryContributor;
use Capell\AgentDelivery\Contracts\AgentDeliveryMetadataContributor;
use Capell\AgentDelivery\Contracts\AgentDeliveryReferenceContributor;
use Capell\AgentDelivery\Contracts\AgentDeliveryRelatedUrlContributor;
use Capell\AgentDelivery\Health\AgentDeliveryHealthCheck;
use Capell\AgentDelivery\Manifest\AgentDeliveryContractsContribution;
use Capell\AgentDelivery\Manifest\AgentDeliveryRoutesContribution;
use Capell\AgentDelivery\Tests\AgentDeliveryTestCase;
use Capell\Core\Contracts\Extensions\ChecksExtensionHealth;
use Capell\Core\Contracts\Extensions\ExtensionContribution;
use Capell\Core\Contracts\Extensions\RegistersExtensionRoute;
use Capell\Core\Support\Manifest\ManifestValidator;
use Illuminate\Support\Facades\Gate;

uses(AgentDeliveryTestCase::class);

it('declares shipped agent delivery manifest contributions', function (): void {
    $packagePath = dirname(__DIR__, 3);
    $manifest = capell_json_file_array($packagePath . '/capell.json');
    $composer = capell_json_file_array($packagePath . '/composer.json');
    $contributions = data_get($manifest, 'contributes');

    throw_unless(is_array($contributions), RuntimeException::class, 'Expected Agent Delivery manifest contributions.');

    (new ManifestValidator)->validate($manifest, $composer, 'capell-app/api', $packagePath . '/capell.json');

    expect($manifest)
        ->toHaveKey('manifest-version', 3)
        ->toHaveKey('name', 'capell-app/api')
        ->toHaveKey('namespace', 'Capell\\Api')
        ->and(data_get($manifest, 'security.publicSurface.routeNames'))->toContain(...[
            'GET /api/capell/agent/v1/discovery (capell-agent-delivery.discovery)',
            'GET /api/capell/agent/v1/pages (capell-agent-delivery.pages.index)',
            'GET /api/capell/agent/v1/pages/chunks (capell-agent-delivery.pages.chunks)',
            'GET /api/capell/agent/v1/pages/manifest (capell-agent-delivery.pages.manifest)',
        ])
        ->and(data_get($manifest, 'security.publicSurface.auth'))->toBe('public')
        ->and(data_get($manifest, 'security.publicSurface.throttledRoutes'))->toContain(...[
            'GET /api/capell/agent/v1/discovery (capell-agent-delivery.discovery)',
            'GET /api/capell/agent/v1/pages (capell-agent-delivery.pages.index)',
            'GET /api/capell/agent/v1/pages/chunks (capell-agent-delivery.pages.chunks)',
            'GET /api/capell/agent/v1/pages/manifest (capell-agent-delivery.pages.manifest)',
        ])
        ->and(data_get($manifest, 'performance.cacheTags'))->toContain('agent-delivery')
        ->and(data_get($manifest, 'capabilities'))->toContain(...['agent-delivery', 'public-page-manifest', 'public-page-chunks'])
        ->and(data_get($manifest, 'healthChecks.*.class'))->toContain(AgentDeliveryHealthCheck::class)
        ->and(data_get($manifest, 'contributionTraceability.deferredContributions'))->toBe([]);

    expect($contributions)
        ->toContain([
            'type' => 'route',
            'class' => AgentDeliveryRoutesContribution::class,
            'apiSurface' => 'public-json',
            'endpointType' => 'public-api-endpoint',
            'version' => 'v1',
            'methods' => ['GET'],
            'contentType' => 'application/json',
            'auth' => 'public',
            'cachePolicy' => 'short-lived-public-json',
            'cacheVariation' => ['site', 'language', 'url', 'page'],
            'conditionalRequests' => true,
            'responseHeaders' => [
                'X-Capell-Agent-Delivery-Version',
                'X-Capell-Cache-Tags',
                'X-Capell-Agent-Delivery-Variation',
                'Cache-Control',
                'Vary',
                'ETag',
                'Last-Modified',
            ],
            'routes' => [
                'capell-agent-delivery.discovery',
                'capell-agent-delivery.pages.index',
                'capell-agent-delivery.pages.manifest',
                'capell-agent-delivery.pages.chunks',
            ],
            'prefix' => 'api/capell/agent/v1',
            'middleware' => [
                'api',
                'throttle:capell-agent-delivery',
            ],
        ])
        ->toContain([
            'type' => 'agent-capability',
            'class' => AgentDeliveryContractsContribution::class,
            'contracts' => [
                AgentDeliveryContributor::class,
                AgentDeliveryMetadataContributor::class,
                AgentDeliveryChunkContributor::class,
                AgentDeliveryReferenceContributor::class,
                AgentDeliveryRelatedUrlContributor::class,
            ],
        ])
        ->toContain([
            'type' => 'health-check',
            'class' => AgentDeliveryHealthCheck::class,
        ]);

    expect(class_implements(AgentDeliveryRoutesContribution::class))->toContain(RegistersExtensionRoute::class)
        ->and(class_implements(AgentDeliveryContractsContribution::class))->toContain(ExtensionContribution::class)
        ->and(class_implements(AgentDeliveryHealthCheck::class))->toContain(ChecksExtensionHealth::class);
});

it('reports an authenticated access mode that has nothing to sign the caller in or authorise them', function (): void {
    config()->set('capell-agent-delivery.access_mode', 'authenticated');
    config()->set('capell-agent-delivery.public_pages.auth_middleware', null);
    config()->set('capell-agent-delivery.access_ability', null);
    config()->set('capell-agent-delivery.access_guard', 'missing-guard');

    $failing = (new AgentDeliveryHealthCheck)->accessConfigurationCheck();

    config()->set('capell-agent-delivery.public_pages.auth_middleware', 'auth');
    config()->set('capell-agent-delivery.access_ability', 'read-agent-delivery');
    config()->set('capell-agent-delivery.access_guard', null);
    Gate::define('read-agent-delivery', static fn (): bool => true);

    expect($failing->passed)->toBeFalse()
        ->and($failing->message)->toContain('auth_middleware')->toContain('missing-guard')->toContain('access_ability')
        ->and((new AgentDeliveryHealthCheck)->accessConfigurationCheck()->passed)->toBeTrue();
});
