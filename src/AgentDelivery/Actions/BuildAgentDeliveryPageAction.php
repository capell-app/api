<?php

declare(strict_types=1);

namespace Capell\AgentDelivery\Actions;

use Capell\AgentDelivery\Data\AgentDeliveryPageData;
use Capell\AgentDelivery\Support\AgentDeliveryRegistry;
use Capell\Core\Actions\SiteDomains\ResolveSiteDomainAction;
use Capell\Core\Contracts\Pageable;
use Capell\Core\Data\PublicPageFieldsData;
use Capell\Core\Data\PublicRead\PublicPageReadCandidateData;
use Capell\Core\Data\SiteDomains\SiteRequestTargetData;
use Capell\Core\Models\Language;
use Capell\Core\Models\PageUrl;
use Capell\Core\Models\Site;
use Capell\Core\Models\SiteDomain;
use Capell\Core\Support\PublicRead\PublicPageReadEligibilityRegistry;
use Capell\LayoutBuilder\Actions\ContentBlocks\ReadPageBlocksAction;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Str;
use Lorisleiva\Actions\Concerns\AsFake;
use Lorisleiva\Actions\Concerns\AsObject;
use Throwable;

/**
 * @method static AgentDeliveryPageData run(Pageable $page, Site $site, Language $language, PublicPageFieldsData $fields)
 */
final class BuildAgentDeliveryPageAction
{
    use AsFake;
    use AsObject;

    public function __construct(private readonly AgentDeliveryRegistry $registry) {}

    /**
     * @param  Pageable<Model>  $page
     */
    public function handle(Pageable $page, Site $site, Language $language, PublicPageFieldsData $fields): AgentDeliveryPageData
    {
        $content = $this->readableContent($page, $site, $language, $fields->content);
        $body = $this->plainText($content);
        $metadata = array_merge(
            $this->publicMetadata($fields),
            $this->registry->metadata($page, $site, $language),
        );

        $alternates = $this->alternates($page);
        $references = array_values(array_merge(
            $this->references($fields->meta),
            $this->registry->references($page, $site, $language),
        ));
        $relatedUrls = $this->registry->relatedUrls($page, $site, $language);
        $readable = $this->publiclyReadableUrls(
            [...array_values($alternates), ...array_column($references, 'url'), ...$relatedUrls],
            $site,
            $language,
            $this->publishingDomain($site),
        );

        return new AgentDeliveryPageData(
            canonicalUrl: $this->canonicalUrl($page, $fields),
            url: $fields->url ?? '/',
            language: $language->locale ?? $language->code,
            alternates: array_filter($alternates, static fn (string $url): bool => isset($readable[$url])),
            title: $fields->title,
            headings: $this->headings($content, $fields->title),
            summary: $this->summary($fields, $body),
            body: $body,
            metadata: $metadata,
            references: array_values(array_filter($references, static fn (array $reference): bool => isset($reference['url']) && isset($readable[$reference['url']]))),
            publishedAt: $this->dateAttribute($page, 'visible_from'),
            lastUpdatedAt: $this->dateAttribute($page, 'updated_at'),
            relatedUrls: array_values(array_filter($relatedUrls, static fn (string $url): bool => isset($readable[$url]))),
            schema: $this->schema($fields, $language, $body, $page),
        );
    }

    /**
     * A page made of blocks as the words its blocks show a visitor. Only a block knows which of its fields are words.
     *
     * @param  Pageable<Model>  $page
     * @param  string|array<array-key, mixed>|null  $content
     * @return string|array<array-key, mixed>|null
     */
    private function readableContent(Pageable $page, Site $site, Language $language, string|array|null $content): string|array|null
    {
        $blocks = is_string($content) && str_starts_with(ltrim($content), '[') ? json_decode($content, true) : $content;

        $html = $page instanceof Model && is_array($blocks) && ReadPageBlocksAction::areBlocks($blocks)
            ? implode("\n", ReadPageBlocksAction::run($page, $blocks, $site, $language))
            : $content;

        if (! is_string($html)) {
            return $html;
        }

        // Text and headings are cut out at each ">", which a class or the description of a picture may hold too.
        return preg_replace(['/<!--.*?-->/s', '/<(\/?[a-z][^\s>\/]*+)(?:[^">]++|"[^"]*+")*+>/i'], ['', '<$1>'], $html) ?? $html;
    }

    /**
     * Alternates, references and related URLs can point at pages an anonymous
     * visitor may not read, so each is checked before it is published.
     *
     * Relative addresses are resolved against the domain the page is
     * published on.
     *
     * @param  list<string>  $urls
     * @return array<string, true>
     */
    private function publiclyReadableUrls(array $urls, Site $site, Language $language, ?string $publishedOn): array
    {
        $urls = array_values(array_unique($urls));
        $decisions = resolve(PublicPageReadEligibilityRegistry::class)->allowsMany(array_map(
            static fn (string $url): PublicPageReadCandidateData => new PublicPageReadCandidateData(
                url: $url,
                siteId: is_numeric($site->getKey()) ? (int) $site->getKey() : null,
                languageId: is_numeric($language->getKey()) ? (int) $language->getKey() : null,
                publishedOn: $publishedOn,
            ),
            $urls,
        ));
        $readable = [];

        foreach ($urls as $position => $url) {
            if ($decisions[$position]) {
                $readable[$url] = true;
            }
        }

        return $readable;
    }

    private function canonicalUrl(Pageable $page, PublicPageFieldsData $fields): string
    {
        $pageUrl = $this->pageUrl($page);

        if ($pageUrl instanceof PageUrl) {
            $this->resolveSiteDomain($pageUrl);

            return $pageUrl->full_url;
        }

        return $fields->url ?? '/';
    }

    /**
     * @return array<string, mixed>
     */
    private function publicMetadata(PublicPageFieldsData $fields): array
    {
        return array_filter([
            'description' => $this->metaString($fields->meta, 'description'),
        ], static fn (mixed $value): bool => $value !== null && $value !== '');
    }

    /**
     * @param  Pageable<Model>  $page
     * @return array<string, string>
     */
    private function alternates(Pageable $page): array
    {
        if (! $page instanceof Model) {
            return [];
        }

        $resolvedSiteDomain = $this->pageUrl($page)?->siteDomain;

        /** @var iterable<int, PageUrl> $pageUrls */
        $pageUrls = $page->relationLoaded('pageUrls') ? $page->getRelation('pageUrls') : [];
        $alternates = [];

        foreach ($pageUrls as $pageUrl) {
            if (! $pageUrl->status) {
                continue;
            }

            if ($pageUrl->language === null) {
                continue;
            }

            $locale = $pageUrl->language->locale ?? $pageUrl->language->code;
            $alternates[$locale] = $this->fullUrl($pageUrl, $resolvedSiteDomain);
        }

        return $alternates;
    }

    /**
     * @param  string|array<string, mixed>|null  $content
     * @return list<string>
     */
    private function headings(string|array|null $content, ?string $title): array
    {
        $headings = [];

        if (is_string($title) && trim($title) !== '') {
            $headings[] = trim($title);
        }

        if (is_string($content)) {
            preg_match_all('/<h[1-6][^>]*>(.*?)<\/h[1-6]>/is', $content, $matches);

            foreach ($matches[1] as $heading) {
                $text = $this->plainText($heading);

                if ($text !== null && $text !== '') {
                    $headings[] = $text;
                }
            }
        } elseif (is_array($content)) {
            foreach ($this->structuredHeadings($content) as $heading) {
                $headings[] = $heading;
            }
        }

        return array_values(array_unique($headings));
    }

    private function summary(PublicPageFieldsData $fields, ?string $body): ?string
    {
        $description = $this->metaString($fields->meta, 'description');

        if ($description !== null && $description !== '') {
            return $this->plainText($description);
        }

        if ($body === null || $body === '') {
            return null;
        }

        return Str::words($body, 40, '');
    }

    /**
     * @param  array<string, mixed>  $content
     * @return list<string>
     */
    private function structuredHeadings(array $content): array
    {
        $headings = data_get($content, 'agent_delivery.headings', []);

        if (! is_array($headings)) {
            return [];
        }

        return array_values(array_filter(
            array_map(
                static fn (mixed $heading): ?string => is_string($heading) && trim($heading) !== '' ? trim($heading) : null,
                $headings,
            ),
        ));
    }

    /**
     * @param  array<string, mixed>  $meta
     * @return list<array<string, string>>
     */
    private function references(array $meta): array
    {
        $references = $meta['references'] ?? [];

        if (! is_array($references)) {
            return [];
        }

        $safe = [];

        foreach ($references as $reference) {
            if (! is_array($reference)) {
                continue;
            }

            $url = $reference['url'] ?? null;
            if (! is_string($url)) {
                continue;
            }

            if (! $this->isPublicUrl($url)) {
                continue;
            }

            $safe[] = array_filter([
                'title' => is_string($reference['title'] ?? null) ? $this->plainText($reference['title']) : null,
                'url' => $url,
            ], static fn (?string $value): bool => $value !== null && $value !== '');
        }

        return $safe;
    }

    /**
     * @param  string|array<string, mixed>|null  $content
     */
    private function plainText(string|array|null $content): ?string
    {
        if ($content === null || is_array($content)) {
            return null;
        }

        $content = preg_replace('/<(script|style)\b[^>]*>.*?<\/\1>/is', '', $content) ?? $content;
        $content = preg_replace('/<[^>]+>/', ' ', $content) ?? $content;

        $text = html_entity_decode($content, ENT_QUOTES | ENT_HTML5, 'UTF-8');
        $text = preg_replace('/\s+/u', ' ', $text);

        return is_string($text) ? trim($text) : null;
    }

    /**
     * @param  array<string, mixed>  $meta
     */
    private function metaString(array $meta, string $key): ?string
    {
        $value = $meta[$key] ?? null;

        return is_scalar($value) ? (string) $value : null;
    }

    private function dateAttribute(Pageable $page, string $attribute): ?string
    {
        if (! $page instanceof Model) {
            return null;
        }

        $value = $page->getAttribute($attribute);

        return is_object($value) && method_exists($value, 'toIso8601String') ? $value->toIso8601String() : null;
    }

    /**
     * @param  Pageable<Model>  $page
     * @return array<string, mixed>
     */
    private function schema(PublicPageFieldsData $fields, Language $language, ?string $body, Pageable $page): array
    {
        return array_filter([
            '@context' => 'https://schema.org',
            '@type' => 'WebPage',
            'url' => $this->canonicalUrl($page, $fields),
            'name' => $fields->title,
            'headline' => $fields->title,
            'description' => $this->summary($fields, $body),
            'inLanguage' => $language->locale ?? $language->code,
            'datePublished' => $this->dateAttribute($page, 'visible_from'),
            'dateModified' => $this->dateAttribute($page, 'updated_at'),
        ], static fn (mixed $value): bool => $value !== null && $value !== '');
    }

    private function isPublicUrl(string $url): bool
    {
        return str_starts_with($url, 'https://') || str_starts_with($url, 'http://');
    }

    private function fullUrl(PageUrl $pageUrl, ?SiteDomain $resolvedSiteDomain): string
    {
        $siteDomain = $this->resolveSiteDomain($pageUrl);

        if ($resolvedSiteDomain instanceof SiteDomain) {
            if ($siteDomain instanceof SiteDomain && $siteDomain->getRawOriginal('domain') === null) {
                $siteDomain->setAttribute('domain', $resolvedSiteDomain->domain);

                if ($siteDomain->getRawOriginal('scheme') === null || $siteDomain->getRawOriginal('scheme') === false) {
                    $siteDomain->setAttribute('scheme', $resolvedSiteDomain->scheme);
                }
            }
        }

        return $pageUrl->full_url;
    }

    private function resolveSiteDomain(PageUrl $pageUrl): ?SiteDomain
    {
        $siteDomain = $pageUrl->siteDomain;

        if ($siteDomain instanceof SiteDomain) {
            return $siteDomain;
        }

        $pageUrl->unsetRelation('siteDomain');
        $pageUrl->load('siteDomain');

        $siteDomain = $pageUrl->siteDomain;

        return $siteDomain instanceof SiteDomain ? $siteDomain : null;
    }

    /**
     * @param  Pageable<Model>  $page
     */
    /**
     * The domain this manifest is served from, host and path prefix together.
     * Relative references resolve against it; without one they are denied.
     */
    private function publishingDomain(Site $site): ?string
    {
        if (! app()->bound('request')) {
            return null;
        }

        try {
            $site->loadMissing('siteDomains');
            $resolution = ResolveSiteDomainAction::run(
                SiteRequestTargetData::fromUrl(request()->fullUrl()),
                $site->newCollection([$site]),
            );
        } catch (Throwable) {
            return null;
        }

        return $resolution?->siteDomainForRequest()->full_url;
    }

    private function pageUrl(Pageable $page): ?PageUrl
    {
        if (! $page instanceof Model) {
            return null;
        }

        $pageUrl = $page->getRelationValue('pageUrl');

        return $pageUrl instanceof PageUrl ? $pageUrl : null;
    }
}
