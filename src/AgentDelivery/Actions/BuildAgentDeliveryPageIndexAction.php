<?php

declare(strict_types=1);

namespace Capell\AgentDelivery\Actions;

use Capell\AgentDelivery\Data\AgentDeliveryPageIndexEntryData;
use Capell\AgentDelivery\Support\AgentDeliveryOptOut;
use Capell\Core\Actions\PublicRead\PageUrlsArePubliclyReadableAction;
use Capell\Core\Enums\UrlTypeEnum;
use Capell\Core\Models\Blueprint;
use Capell\Core\Models\Language;
use Capell\Core\Models\Page;
use Capell\Core\Models\PageUrl;
use Capell\Core\Models\Site;
use Capell\Core\Models\SiteDomain;
use Illuminate\Contracts\Database\Eloquent\Builder as BuilderContract;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Collection as SupportCollection;
use Lorisleiva\Actions\Concerns\AsFake;
use Lorisleiva\Actions\Concerns\AsObject;

/**
 * @method static list<AgentDeliveryPageIndexEntryData> run(Site $site, Language $language, ?SiteDomain $publishingDomain = null, ?string $after = null, ?int $limit = null)
 */
final class BuildAgentDeliveryPageIndexAction
{
    use AsFake;
    use AsObject;

    private const int BATCH_SIZE = 500;

    /** A short list still reads this many addresses at a time, so pages that are left out cost few queries. */
    private const int SMALLEST_BATCH = 100;

    /**
     * @param  SiteDomain|null  $publishingDomain  the domain the index is served from: every link is built on it and judged on it
     * @param  string|null  $after  the address the list goes on after, in the order of the addresses
     * @param  int|null  $limit  how many pages to name at most; null names every page
     * @return list<AgentDeliveryPageIndexEntryData>
     */
    public function handle(Site $site, Language $language, ?SiteDomain $publishingDomain = null, ?string $after = null, ?int $limit = null): array
    {
        $entries = [];
        $batchSize = max(self::SMALLEST_BATCH, $limit ?? self::BATCH_SIZE);

        do {
            $addresses = $this->nextAddresses($site, $language, $after, $batchSize);
            $last = $addresses->last();

            if (! is_string($last)) {
                break;
            }

            $pageUrls = $this->pageUrls($site, $language, $after, $last);
            array_push($entries, ...$this->entries($pageUrls, $site, $language, $publishingDomain));
            $after = $last;
        } while ($addresses->count() === $batchSize && ($limit === null || count($entries) < $limit));

        return array_slice($entries, 0, $limit);
    }

    /**
     * The next addresses of the site in their own order, whatever they lead to. Asked for nothing else, the database
     * reads them from the index that holds them in that order; with more conditions MySQL reads and sorts them all.
     *
     * @return SupportCollection<int, mixed>
     */
    private function nextAddresses(Site $site, Language $language, ?string $after, int $size): SupportCollection
    {
        return PageUrl::query()
            ->withoutGlobalScopes()
            ->where('site_id', $site->getKey())
            ->where('language_id', $language->getKey())
            ->when($after !== null, fn (BuilderContract $query): BuilderContract => $query->where('url', '>', $after))
            ->orderBy('url')
            ->limit($size)
            ->toBase()
            ->pluck('url');
    }

    /**
     * Those of these addresses that are in use and lead to a page.
     *
     * @return Collection<int, PageUrl>
     */
    private function pageUrls(Site $site, Language $language, ?string $after, string $last): Collection
    {
        return PageUrl::query()
            ->where('site_id', $site->getKey())
            ->where('language_id', $language->getKey())
            ->when($after !== null, fn (BuilderContract $query): BuilderContract => $query->where('url', '>', $after))
            ->where('url', '<=', $last)
            ->where('pageable_type', (new Page)->getMorphClass())
            ->where('status', true)
            ->where(function (BuilderContract $query): void {
                $query
                    ->whereNull('type')
                    ->orWhere('type', '!=', UrlTypeEnum::Redirect);
            })
            ->with('siteDomain')
            ->orderBy('url')
            ->get();
    }

    /**
     * @param  Collection<int, PageUrl>  $pageUrls
     * @return list<AgentDeliveryPageIndexEntryData>
     */
    private function entries(Collection $pageUrls, Site $site, Language $language, ?SiteDomain $publishingDomain): array
    {
        $pages = $this->pages($pageUrls->pluck('pageable_id')->all(), $site, $language);
        $offered = [];

        foreach ($pageUrls as $pageUrl) {
            $page = $pages->find($pageUrl->pageable_id);

            if (! $page instanceof Page || $this->isOptedOut($page)) {
                continue;
            }

            $pageUrl->setRelation('pageable', $page);

            if ($publishingDomain instanceof SiteDomain) {
                $pageUrl->setRelation('siteDomain', $publishingDomain);
            }

            $offered[] = $pageUrl;
        }

        $readable = PageUrlsArePubliclyReadableAction::run($offered);
        $entries = [];

        foreach ($offered as $position => $pageUrl) {
            if ($readable[$position]) {
                $entries[] = $this->entry($pageUrl, $language);
            }
        }

        return $entries;
    }

    /**
     * @param  array<array-key, mixed>  $ids
     * @return Collection<int, Page>
     */
    private function pages(array $ids, Site $site, Language $language): Collection
    {
        return Page::query()
            ->whereKey($ids)
            ->where('site_id', $site->getKey())
            ->whereIn('blueprint_id', Blueprint::query()->enabled()->accessible()->pluck('id'))
            ->publishedDate()
            ->with(['translations' => fn (BuilderContract $query): BuilderContract => $query
                ->select(['id', 'translatable_type', 'translatable_id', 'language_id', 'meta'])
                ->where('language_id', $language->getKey())])
            ->get();
    }

    private function entry(PageUrl $pageUrl, Language $language): AgentDeliveryPageIndexEntryData
    {
        $page = $pageUrl->pageable;
        $lastUpdatedAt = $page instanceof Model && is_object($page->getAttribute('updated_at')) && method_exists($page->getAttribute('updated_at'), 'toIso8601String')
            ? $page->getAttribute('updated_at')->toIso8601String()
            : null;
        $locale = $language->locale ?? $language->code;

        return new AgentDeliveryPageIndexEntryData(
            canonicalUrl: $pageUrl->full_url,
            url: $pageUrl->url,
            language: $locale,
            lastUpdatedAt: $lastUpdatedAt,
            manifestUrl: route('capell-agent-delivery.pages.manifest', ['url' => $pageUrl->url, 'locale' => $locale]),
            chunksUrl: route('capell-agent-delivery.pages.chunks', ['url' => $pageUrl->url, 'locale' => $locale]),
        );
    }

    private function isOptedOut(Page $page): bool
    {
        if (AgentDeliveryOptOut::applies((array) $page->getAttribute('meta'))) {
            return true;
        }

        return $page->translations->contains(
            static fn (Model $translation): bool => AgentDeliveryOptOut::applies((array) $translation->getAttribute('meta')),
        );
    }
}
