<?php

declare(strict_types=1);

use Capell\AgentDelivery\Support\AgentDeliverySwitch;
use Capell\Api\Upgrade\EnableApiUpgradeTask;
use Capell\Core\Actions\InstallPackageAction;
use Capell\Core\Data\PackageData;
use Capell\Core\Data\UpgradeContext;
use Capell\Core\Enums\ExtensionStatusEnum;
use Capell\Core\Facades\CapellCore;
use Capell\Core\Models\CapellExtension;

// The test app marks API installed; each test here sets up its own installed records.
beforeEach(fn () => CapellExtension::query()->delete());

function recordApiExtension(string $name, ExtensionStatusEnum $status): void
{
    CapellExtension::query()->create(['composer_name' => $name, 'name' => $name, 'status' => $status, 'installed_at' => now()]);
}

function runApiUpgradeTask(): bool
{
    return resolve(EnableApiUpgradeTask::class)->run(new UpgradeContext(composerVersions: [], ledgerVersions: [], appliedStepIds: []));
}

it('is run by capell:upgrade', function (): void {
    $tasks = array_map(static fn (object $task): string => $task::class, iterator_to_array(app()->tagged('capell.upgrade-tasks')));

    expect($tasks)->toContain(EnableApiUpgradeTask::class)
        ->and(resolve(EnableApiUpgradeTask::class)->label())->not->toContain('::');
});

it('turns API on for a site that had Agent Delivery, then clears the old record', function (?ExtensionStatusEnum $api): void {
    recordApiExtension('capell-app/agent-delivery', ExtensionStatusEnum::Enabled);
    if ($api instanceof ExtensionStatusEnum) {
        recordApiExtension('capell-app/api', $api);
    }

    InstallPackageAction::shouldRun()->once()->withArgs(static fn (PackageData $package): bool => $package->name === 'capell-app/api');

    expect(runApiUpgradeTask())->toBeTrue()
        ->and(CapellExtension::query()->where('composer_name', 'capell-app/agent-delivery')->exists())->toBeFalse();
})->with([
    'API never installed' => [null],
    'an earlier attempt failed' => [ExtensionStatusEnum::Failed],
]);

it('installs Layout Builder first when the site does not have it', function (): void {
    recordApiExtension('capell-app/agent-delivery', ExtensionStatusEnum::Enabled);
    CapellCore::forcePackageInstalled('capell-app/layout-builder', false);
    $installed = [];
    InstallPackageAction::shouldRun()->twice()->andReturnUsing(static function (PackageData $package) use (&$installed): void {
        $installed[] = $package->name;
    });

    expect(runApiUpgradeTask())->toBeTrue()
        ->and($installed)->toBe(['capell-app/layout-builder', 'capell-app/api']);
});

it('keeps the old record when the install fails, so the next upgrade can retry', function (): void {
    recordApiExtension('capell-app/agent-delivery', ExtensionStatusEnum::Enabled);
    InstallPackageAction::shouldRun()->once()->andThrow(new RuntimeException('Migration failed.'));

    expect(runApiUpgradeTask(...))->toThrow(RuntimeException::class, 'Migration failed.')
        ->and(CapellExtension::query()->where('composer_name', 'capell-app/agent-delivery')->exists())->toBeTrue();
});

it('leaves API alone when Agent Delivery was not in use or API was already settled', function (?ExtensionStatusEnum $former, ?ExtensionStatusEnum $current): void {
    if ($former instanceof ExtensionStatusEnum) {
        recordApiExtension('capell-app/agent-delivery', $former);
    }

    if ($current instanceof ExtensionStatusEnum) {
        recordApiExtension('capell-app/api', $current);
    }

    InstallPackageAction::shouldNotRun();

    expect(runApiUpgradeTask())->toBeTrue()
        ->and(CapellExtension::query()->where('composer_name', 'capell-app/agent-delivery')->exists())->toBeFalse()
        ->and(CapellExtension::query()->where('composer_name', 'capell-app/api')->value('status'))->toBe($current);
})->with([
    'never installed' => [null, null],
    'Agent Delivery turned off' => [ExtensionStatusEnum::Disabled, null],
    'API turned off' => [ExtensionStatusEnum::Enabled, ExtensionStatusEnum::Disabled],
    'API already on' => [ExtensionStatusEnum::Enabled, ExtensionStatusEnum::Enabled],
]);

it('covers every package that Composer replaces', function (): void {
    $composer = capell_json_file_array(dirname(__DIR__, 2) . '/composer.json');
    $replaced = data_get($composer, 'replace');
    assert(is_array($replaced));

    expect(EnableApiUpgradeTask::FORMER_PACKAGES)->toEqualCanonicalizing(array_keys($replaced));
});

it('keeps the AI addresses on for a site that had Agent Delivery on', function (?ExtensionStatusEnum $api): void {
    config()->set('capell-agent-delivery.enabled', false);
    recordApiExtension('capell-app/agent-delivery', ExtensionStatusEnum::Enabled);
    if ($api instanceof ExtensionStatusEnum) {
        recordApiExtension('capell-app/api', $api);
    }

    InstallPackageAction::shouldRun()->zeroOrMoreTimes();

    expect(AgentDeliverySwitch::isOn())->toBeFalse()
        ->and(runApiUpgradeTask())->toBeTrue()
        ->and(AgentDeliverySwitch::isOn())->toBeTrue();
})->with([
    'API never installed' => [null],
    'API already on' => [ExtensionStatusEnum::Enabled],
]);

it('leaves the AI addresses off for a site that never used Agent Delivery or had it off', function (?ExtensionStatusEnum $former): void {
    config()->set('capell-agent-delivery.enabled', false);
    if ($former instanceof ExtensionStatusEnum) {
        recordApiExtension('capell-app/agent-delivery', $former);
    }

    InstallPackageAction::shouldNotRun();

    expect(runApiUpgradeTask())->toBeTrue()
        ->and(AgentDeliverySwitch::isOn())->toBeFalse();
})->with([
    'never installed' => [null],
    'Agent Delivery turned off' => [ExtensionStatusEnum::Disabled],
]);
