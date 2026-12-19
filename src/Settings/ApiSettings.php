<?php

declare(strict_types=1);

namespace Capell\Api\Settings;

use Capell\Api\Filament\Settings\ApiSettingsSchema;
use Capell\Core\Contracts\SettingsContract;
use Capell\Core\Contracts\SettingsSchemaContract;
use Override;
use Spatie\LaravelSettings\Settings;

class ApiSettings extends Settings implements SettingsContract, SettingsSchemaContract
{
    /** The read-only addresses AI tools use. Off until a site turns them on. */
    public bool $agent_delivery_enabled = false;

    #[Override]
    public static function group(): string
    {
        return 'api';
    }

    #[Override]
    public static function schema(): string
    {
        return ApiSettingsSchema::class;
    }
}
