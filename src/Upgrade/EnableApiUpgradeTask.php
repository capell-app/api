<?php

declare(strict_types=1);

namespace Capell\Api\Upgrade;

use Capell\AgentDelivery\Support\AgentDeliverySwitch;
use Capell\Api\Providers\ApiServiceProvider;
use Capell\Core\Actions\InstallPackageAction;
use Capell\Core\Contracts\UpgradeTaskContract;
use Capell\Core\Data\UpgradeContext;
use Capell\Core\Enums\ExtensionStatusEnum;
use Capell\Core\Facades\CapellCore;
use Capell\Core\Models\CapellExtension;
use Override;

/**
 * Composer swaps Agent Delivery for API, but a site's installed record still names Agent Delivery, so AI tools would
 * stop getting its pages. This turns API on for those sites, keeps the AI addresses on (they are off on new installs)
 * and clears the old record.
 *
 * A task rather than an upgrade step, because steps run in a transaction and installing a package runs migrations.
 */
final class EnableApiUpgradeTask implements UpgradeTaskContract
{
    public const string TAG = 'capell.upgrade-tasks';

    /** @var list<string> */
    public const array FORMER_PACKAGES = ['capell-app/agent-delivery'];

    #[Override]
    public function label(): string
    {
        return (string) __('capell-api::agent-delivery.upgrade_enable');
    }

    #[Override]
    public function run(UpgradeContext $context): bool
    {
        $former = CapellExtension::query()->whereIn('composer_name', self::FORMER_PACKAGES)->get();

        if ($former->contains('status', ExtensionStatusEnum::Enabled)) {
            if ($this->neverSettled()) {
                $this->install(ApiServiceProvider::$packageName);
            }

            AgentDeliverySwitch::store(true);
        }

        $former->each(static fn (CapellExtension $extension): ?bool => $extension->delete());

        return true;
    }

    /** API needs Layout Builder, which an Agent Delivery site may never have installed. */
    private function install(string $name): void
    {
        foreach (array_filter(CapellCore::getMissingRequirements($name), is_string(...)) as $requirement) {
            $this->install($requirement);
        }

        InstallPackageAction::run(CapellCore::getPackage($name), arguments: ['--no-interaction' => true]);
    }

    /** Someone who already turned API on or off keeps that choice; a failed attempt is tried again. */
    private function neverSettled(): bool
    {
        $status = CapellExtension::query()
            ->where('composer_name', ApiServiceProvider::$packageName)
            ->first()
            ?->status;

        return ! in_array($status, [ExtensionStatusEnum::Enabled, ExtensionStatusEnum::Disabled], true);
    }
}
