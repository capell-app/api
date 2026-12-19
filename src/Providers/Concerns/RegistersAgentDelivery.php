<?php

declare(strict_types=1);

namespace Capell\Api\Providers\Concerns;

use Capell\AgentDelivery\Bridges\SiteDiscovery\AgentDeliveryGeneratedOutputCoverageSource;
use Capell\AgentDelivery\Contracts\AgentDeliveryChunkContributor;
use Capell\AgentDelivery\Contracts\AgentDeliveryContributor;
use Capell\AgentDelivery\Contracts\AgentDeliveryMetadataContributor;
use Capell\AgentDelivery\Contracts\AgentDeliveryReferenceContributor;
use Capell\AgentDelivery\Contracts\AgentDeliveryRelatedUrlContributor;
use Capell\AgentDelivery\Support\AgentDeliveryRegistry;
use Capell\Core\Facades\CapellCore;
use Illuminate\Cache\RateLimiting\Limit;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\RateLimiter;

/** The plain-text copy of published pages that AI tools read. */
trait RegistersAgentDelivery
{
    protected function registerAgentDeliveryBindings(): void
    {
        $this->app->singleton(AgentDeliveryRegistry::class);
    }

    protected function registerAgentDeliveryRateLimiter(): void
    {
        RateLimiter::for('capell-agent-delivery', static function (Request $request): Limit {
            $maxAttempts = config('capell-agent-delivery.public_pages.rate_limit_per_minute', 60);

            return Limit::perMinute(is_int($maxAttempts) ? $maxAttempts : 60)
                ->by((string) $request->ip());
        });
    }

    protected function bootAgentDelivery(): void
    {
        $this->registerAgentDeliveryContributors();

        if (CapellCore::isPackageAvailable('capell-app/site-discovery')) {
            AgentDeliveryGeneratedOutputCoverageSource::register($this->app);
        }
    }

    private function registerAgentDeliveryContributors(): void
    {
        $registry = $this->app->make(AgentDeliveryRegistry::class);

        foreach ($this->app->tagged(AgentDeliveryContributor::TAG) as $contributor) {
            if ($contributor instanceof AgentDeliveryContributor) {
                $registry->register($contributor);
            }
        }

        foreach ($this->app->tagged(AgentDeliveryMetadataContributor::TAG) as $contributor) {
            if ($contributor instanceof AgentDeliveryMetadataContributor) {
                $registry->registerMetadataContributor($contributor);
            }
        }

        foreach ($this->app->tagged(AgentDeliveryChunkContributor::TAG) as $contributor) {
            if ($contributor instanceof AgentDeliveryChunkContributor) {
                $registry->registerChunkContributor($contributor);
            }
        }

        foreach ($this->app->tagged(AgentDeliveryReferenceContributor::TAG) as $contributor) {
            if ($contributor instanceof AgentDeliveryReferenceContributor) {
                $registry->registerReferenceContributor($contributor);
            }
        }

        foreach ($this->app->tagged(AgentDeliveryRelatedUrlContributor::TAG) as $contributor) {
            if ($contributor instanceof AgentDeliveryRelatedUrlContributor) {
                $registry->registerRelatedUrlContributor($contributor);
            }
        }
    }
}
