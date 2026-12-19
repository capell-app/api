<?php

declare(strict_types=1);

use Capell\AgentDelivery\Bridges\SiteDiscovery\AgentDeliveryGeneratedOutputCoverageSource;
use Capell\AgentDelivery\Support\AgentDeliverySwitch;
use Capell\AgentDelivery\Tests\AgentDeliveryTestCase;
use Capell\Api\Settings\ApiSettings;
use Capell\SiteDiscovery\Contracts\GeneratedOutputCoverageSource;

use function Pest\Laravel\getJson;

uses(AgentDeliveryTestCase::class);

dataset('agent delivery addresses', [
    'discovery' => ['/api/capell/agent/v1/discovery'],
    'page index' => ['/api/capell/agent/v1/pages'],
    'page manifest' => ['/api/capell/agent/v1/pages/manifest?url=/'],
    'page chunks' => ['/api/capell/agent/v1/pages/chunks?url=/'],
]);

it('is off on a new install', function (): void {
    $config = require dirname(__DIR__, 4) . '/config/capell-agent-delivery.php';

    expect($config['enabled'])->toBeFalse()
        ->and((new ReflectionClass(ApiSettings::class))->getProperty('agent_delivery_enabled')->getDefaultValue())->toBeFalse();
});

it('answers 404 at every address while switched off', function (string $address): void {
    config()->set('capell-agent-delivery.enabled', false);
    config()->set('app.debug', false);

    getJson('http://example.com' . $address)
        ->assertNotFound()
        ->assertExactJson(['message' => 'The route ' . ltrim((string) parse_url($address, PHP_URL_PATH), '/') . ' could not be found.'])
        ->assertHeaderMissing('X-Capell-Cache-Tags');
})->with('agent delivery addresses');

it('answers 404 before asking for a sign-in while switched off', function (): void {
    config()->set('capell-agent-delivery.enabled', false);
    config()->set('capell-agent-delivery.access_mode', 'authenticated');
    config()->set('capell-agent-delivery.access_ability', 'read-agent-delivery');

    getJson('http://example.com/api/capell/agent/v1/discovery')->assertNotFound();
});

it('does not tell Site Discovery about the addresses while switched off', function (): void {
    config()->set('capell-agent-delivery.enabled', false);

    expect(resolve(AgentDeliveryGeneratedOutputCoverageSource::class)->coveredUrls(collect()))->toBeEmpty();
})->skip(fn (): bool => ! interface_exists(GeneratedOutputCoverageSource::class), 'Site Discovery is not loaded.');

it('serves the addresses once a site turns them on', function (bool $config, bool $setting): void {
    config()->set('capell-agent-delivery.enabled', $config);
    AgentDeliverySwitch::store($setting);

    expect(AgentDeliverySwitch::isOn())->toBeTrue();

    getJson('http://example.com/api/capell/agent/v1/discovery')
        ->assertOk()
        ->assertJsonPath('data.type', 'capell-agent-delivery-discovery');
})->with([
    'in the admin setting' => [false, true],
    'in config' => [true, false],
]);

it('reads off when the setting is switched off and config is not set', function (): void {
    config()->set('capell-agent-delivery.enabled', false);
    AgentDeliverySwitch::store(false);

    expect(AgentDeliverySwitch::isOn())->toBeFalse();
});
