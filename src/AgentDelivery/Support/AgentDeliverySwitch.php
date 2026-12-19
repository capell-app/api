<?php

declare(strict_types=1);

namespace Capell\AgentDelivery\Support;

use Capell\Api\Settings\ApiSettings;
use Spatie\LaravelSettings\Migrations\SettingsMigrator;
use Spatie\LaravelSettings\SettingsRepositories\SettingsRepository;
use Throwable;

/**
 * The read-only addresses AI tools use stay off until a site turns them on, in the API settings or in config. While
 * off they answer 404 and nothing advertises them.
 */
final class AgentDeliverySwitch
{
    public const string SETTING = 'agent_delivery_enabled';

    public static function isOn(): bool
    {
        return config('capell-agent-delivery.enabled') === true || self::storedSetting();
    }

    /** Writes the stored setting directly, so it works before the settings migration has run. */
    public static function store(bool $on): void
    {
        $migrator = resolve(SettingsMigrator::class);
        $key = ApiSettings::group() . '.' . self::SETTING;

        if ($migrator->exists($key)) {
            $migrator->update($key, static fn (): bool => $on);

            return;
        }

        $migrator->add($key, $on);
    }

    private static function storedSetting(): bool
    {
        try {
            $properties = resolve(SettingsRepository::class)->getPropertiesInGroup(ApiSettings::group());
        } catch (Throwable) {
            return false;
        }

        return ($properties[self::SETTING] ?? false) === true;
    }
}
