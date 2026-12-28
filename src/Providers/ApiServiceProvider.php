<?php

declare(strict_types=1);

namespace Capell\Api\Providers;

use Capell\Admin\Data\Extensions\ExtensionManagementSurfaceData;
use Capell\Admin\Facades\CapellAdmin;
use Capell\Api\Actions\V1\QueueRevalidationWebhooksAction;
use Capell\Api\Filament\Settings\ApiSettingsSchema;
use Capell\Api\Http\Middleware\EnsureApiIsOn;
use Capell\Api\Listeners\QueueLayoutRevalidation;
use Capell\Api\Listeners\QueuePageRevalidation;
use Capell\Api\Providers\Concerns\RegistersAgentDelivery;
use Capell\Api\Settings\ApiSettings;
use Capell\Api\Upgrade\EnableApiUpgradeTask;
use Capell\Core\Events\FrontendSurrogateKeysInvalidated;
use Capell\Core\Events\PageDeleted;
use Capell\Core\Events\PageSaved;
use Capell\Core\Events\PageUrlChanged;
use Capell\Core\Models\Layout;
use Capell\Core\Support\Packages\AbstractPackageServiceProvider;
use Capell\Core\Support\Packages\RouteGroupIsolation;
use Capell\Core\Support\PublicRead\PublicReadWithdrawalSteps;
use Illuminate\Cache\RateLimiting\Limit;
use Illuminate\Http\Request;
use Illuminate\Routing\Router;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\RateLimiter;
use Override;
use Spatie\LaravelPackageTools\Package;

final class ApiServiceProvider extends AbstractPackageServiceProvider
{
    use RegistersAgentDelivery;

    public static string $name = 'capell-api';

    public static string $packageName = 'capell-app/api';

    #[Override]
    public function configurePackage(Package $package): void
    {
        $package
            ->name(self::$name)
            ->hasConfigFile([self::$name, 'capell-agent-delivery'])
            ->hasTranslations();
    }

    /** The upgrade task is registered before API is installed, because the sites that need it only have Agent Delivery recorded. */
    #[Override]
    public function registeringPackage(): void
    {
        parent::registeringPackage();

        $this->registerAgentDeliveryBindings();
        $this->app->tag([EnableApiUpgradeTask::class], EnableApiUpgradeTask::TAG);
    }

    #[Override]
    public function packageBooted(): void
    {
        $this->registerAgentDeliveryRateLimiter();

        if (EnsureApiIsOn::routesAreBeingSaved()) {
            EnsureApiIsOn::guard($this->app->make(Router::class), $this->loadRoutes(...));
        }
    }

    #[Override]
    protected function bootInstalledRuntime(): void
    {
        $this->registerRoutes();
        $this->registerRateLimiter();
        $this->registerRevalidation();
        $this->registerSettings();
        $this->bootAgentDelivery();
    }

    private function registerSettings(): void
    {
        $this->surface()->settingsClass(ApiSettings::group(), ApiSettings::class);
        $this->surface()->settingsSchema(ApiSettings::group(), ApiSettingsSchema::class);
        CapellAdmin::registerExtensionManagementSurface(ExtensionManagementSurfaceData::settings(
            packageName: self::$packageName,
            label: 'capell-api::settings.surface',
            settingsGroup: ApiSettings::group(),
            icon: 'heroicon-o-code-bracket',
        ));
    }

    private function registerRevalidation(): void
    {
        Event::listen(PageUrlChanged::class, static function (PageUrlChanged $event): void {
            QueueRevalidationWebhooksAction::run('page.url_changed', $event->site_id);
        });
        Event::listen(PageSaved::class, [QueuePageRevalidation::class, 'handle']);
        Event::listen(PageDeleted::class, [QueuePageRevalidation::class, 'handle']);
        Event::listen('eloquent.updated: ' . Layout::class, [QueueLayoutRevalidation::class, 'handle']);
        Event::listen(FrontendSurrogateKeysInvalidated::class, [QueueLayoutRevalidation::class, 'handleKeys']);
        $this->app->make(PublicReadWithdrawalSteps::class)->register('api.headless', static function (?int $siteId): void {
            QueueRevalidationWebhooksAction::run('site.eligibility_changed', $siteId);
        });
    }

    /** Late activation may run inside a foreign route group, so the group stack is cleared while the files load. */
    private function registerRoutes(): void
    {
        // `route:cache` has already been given them by packageBooted(), whether or not the extension is on.
        if (! EnsureApiIsOn::routesAreBeingSaved()) {
            RouteGroupIsolation::run($this->app->make(Router::class), $this->loadRoutes(...));
        }
    }

    private function loadRoutes(): void
    {
        $this->loadRoutesFrom(__DIR__ . '/../../routes/api.php');
        $this->loadRoutesFrom(__DIR__ . '/../../routes/agent-delivery.php');
    }

    private function registerRateLimiter(): void
    {
        RateLimiter::for('capell-api', function (Request $request): Limit {
            $maxAttempts = config('capell-api.public_pages.rate_limit_per_minute', 60);
            $attempts = is_int($maxAttempts) ? $maxAttempts : 60;

            return Limit::perMinute($attempts)
                ->by((string) $request->ip());
        });
    }
}
