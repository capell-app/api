<?php

declare(strict_types=1);

namespace Capell\Api\Filament\Settings;

use Capell\Admin\Filament\Contracts\HasSchema;
use Filament\Forms\Components\Toggle;
use Filament\Schemas\Components\Component;
use Filament\Schemas\Schema;
use Override;

class ApiSettingsSchema implements HasSchema
{
    /**
     * @return array<int, Component>
     */
    #[Override]
    public static function make(Schema $configurator): array
    {
        return [
            Toggle::make('agent_delivery_enabled')
                ->label(__('capell-api::settings.agent_delivery_enabled'))
                ->helperText(__('capell-api::settings.agent_delivery_enabled_helper')),
        ];
    }
}
