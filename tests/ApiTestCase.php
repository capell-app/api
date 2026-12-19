<?php

declare(strict_types=1);

namespace Capell\Api\Tests;

use Capell\Admin\Providers\AdminServiceProvider;
use Capell\Api\Providers\ApiServiceProvider;
use Capell\BlockLibrary\Providers\BlockLibraryServiceProvider;
use Capell\Core\Facades\CapellCore;
use Capell\Frontend\Providers\FrontendServiceProvider;
use Capell\LayoutBuilder\LayoutBuilderServiceProvider;
use Capell\Tests\AbstractTestCase;
use Capell\Tests\Support\ManifestProviders;
use Illuminate\Foundation\Application;
use Laravel\Sanctum\SanctumServiceProvider;
use Livewire\LivewireServiceProvider;
use Override;

abstract class ApiTestCase extends AbstractTestCase
{
    #[Override]
    protected function getPackageServiceName(): string
    {
        return 'capell-api';
    }

    #[Override]
    protected function registersFoundationDiagnosticsFixture(): bool
    {
        return false;
    }

    /**
     * Sanctum's tokens table backs API authentication, so it joins the schema migrated once per class.
     *
     * @return list<string>
     */
    #[Override]
    protected function dependencyMigrationSourceFiles(): array
    {
        $files = glob(dirname(__DIR__, 3) . '/vendor/laravel/sanctum/database/migrations/*.php') ?: [];
        sort($files);

        return [...parent::dependencyMigrationSourceFiles(), ...$files];
    }

    /**
     * @param  Application  $app
     * @return class-string[]
     */
    #[Override]
    protected function getPackageProviders(mixed $app): array
    {
        return [
            ...parent::getPackageProviders($app),
            LivewireServiceProvider::class,
            SanctumServiceProvider::class,
            AdminServiceProvider::class,
            FrontendServiceProvider::class,
            ...ManifestProviders::for('layout-builder'),
            ApiServiceProvider::class,
        ];
    }

    /**
     * @param  Application  $app
     */
    #[Override]
    protected function getEnvironmentSetUp(mixed $app): void
    {
        parent::getEnvironmentSetUp($app);

        CapellCore::forcePackageInstalled(AdminServiceProvider::$packageName);
        CapellCore::forcePackageInstalled(FrontendServiceProvider::$packageName);
        CapellCore::forcePackageInstalled(BlockLibraryServiceProvider::$packageName);
        CapellCore::forcePackageInstalled(ApiServiceProvider::$packageName);
        CapellCore::forcePackageInstalled(LayoutBuilderServiceProvider::$packageName);
    }
}
