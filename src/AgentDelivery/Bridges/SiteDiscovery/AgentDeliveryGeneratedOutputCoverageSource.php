<?php

declare(strict_types=1);

namespace Capell\AgentDelivery\Bridges\SiteDiscovery;

use Capell\AgentDelivery\Support\AgentDeliverySwitch;
use Capell\Core\Facades\CapellCore;
use Capell\Core\Models\Page;
use Capell\Core\Models\PageUrl;
use Capell\SiteDiscovery\Contracts\GeneratedOutputCoverageSource;
use Illuminate\Contracts\Database\Eloquent\Builder as BuilderContract;
use Illuminate\Contracts\Foundation\Application;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Schema;

final class AgentDeliveryGeneratedOutputCoverageSource implements GeneratedOutputCoverageSource
{
    public static function register(Application $app): void
    {
        if (! CapellCore::isPackageAvailable('capell-app/site-discovery')) {
            return;
        }

        $app->singleton(self::class);
        $app->tag([self::class], GeneratedOutputCoverageSource::TAG);
    }

    public static function isRegistered(Application $app): bool
    {
        if (! CapellCore::isPackageAvailable('capell-app/site-discovery')) {
            return false;
        }

        foreach ($app->tagged(GeneratedOutputCoverageSource::TAG) as $source) {
            if ($source instanceof self) {
                return true;
            }
        }

        return false;
    }

    public function key(): string
    {
        return GeneratedOutputCoverageSource::AGENT_DELIVERY;
    }

    /** The entry types come from Site Discovery's contract: the package that owns them arrives with it, so API does not name them. */
    public function coveredUrls(Collection $registryEntries): Collection
    {
        // Switched off, the addresses answer 404, so no page counts as covered by them.
        if (! AgentDeliverySwitch::isOn() || ! Schema::hasTable((new PageUrl)->getTable())) {
            return collect();
        }

        $registryUrlLookup = $registryEntries
            ->filter(static fn ($entry): bool => $entry->indexability->isIndexable() && $entry->isAiDiscoveryEligible)
            ->pluck('canonicalUrl')
            ->mapWithKeys(fn (string $url): array => [$url => true]);

        if ($registryUrlLookup->isEmpty()) {
            return collect();
        }

        return PageUrl::query()
            ->where('status', true)
            ->whereNull('type')
            ->whereHasMorph(
                'pageable',
                [Page::class],
                fn (BuilderContract $query): BuilderContract => $query->where(function (BuilderContract $query): void {
                    $query
                        ->whereNull('meta->agent_delivery->enabled')
                        ->orWhere('meta->agent_delivery->enabled', true);
                })->where(function (BuilderContract $query): void {
                    $query
                        ->whereNull('meta->agent_delivery->exclude')
                        ->orWhere('meta->agent_delivery->exclude', false);
                }),
            )
            ->with('siteDomain')
            ->get()
            ->map(fn (PageUrl $pageUrl): string => $pageUrl->full_url)
            ->filter(fn (string $url): bool => $registryUrlLookup->has($url))
            ->unique()
            ->values();
    }
}
