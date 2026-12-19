<?php

declare(strict_types=1);

use Spatie\LaravelSettings\Migrations\SettingsMigration;

return new class extends SettingsMigration
{
    /** A site upgraded from Agent Delivery may already have the switch on, so an existing value is kept. */
    public function up(): void
    {
        if (! $this->migrator->exists('api.agent_delivery_enabled')) {
            $this->migrator->add('api.agent_delivery_enabled', false);
        }
    }
};
