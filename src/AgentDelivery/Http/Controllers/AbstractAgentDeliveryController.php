<?php

declare(strict_types=1);

namespace Capell\AgentDelivery\Http\Controllers;

use Capell\AgentDelivery\Data\ResolvedAgentDeliveryPageData;
use Capell\Api\Providers\ApiServiceProvider;
use Capell\Core\Contracts\Pageable;
use Capell\Core\Facades\CapellCore;
use Capell\Core\Models\Language;
use Capell\Core\Models\Site;
use Capell\Core\Support\PublicRead\PublicReadEligibilityState;
use Capell\Core\Support\PublicRead\PublicReadProjectionHeaders;
use Carbon\CarbonImmutable;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;
use Throwable;

abstract class AbstractAgentDeliveryController
{
    public const string HEADER_VERSION = 'X-Capell-Agent-Delivery-Version';

    public const string HEADER_CACHE_TAGS = 'X-Capell-Cache-Tags';

    public const string HEADER_CACHE_VARIATION = 'X-Capell-Agent-Delivery-Variation';

    public const string CACHE_VARIATION = 'site,language,url,page';

    protected const string API_VERSION = 'v1';

    protected function notFound(): JsonResponse
    {
        return response()
            ->json(['message' => __('capell-api::agent-delivery.page_not_found')], 404)
            ->header(self::HEADER_VERSION, static::API_VERSION);
    }

    protected function isNotInstalled(): bool
    {
        return ! CapellCore::isPackageInstalled(ApiServiceProvider::$packageName);
    }

    /**
     * @param  array<string, mixed>  $payload
     * @param  list<string>  $cacheTags
     */
    protected function json(array $payload, int $status = 200, array $cacheTags = ['agent-delivery']): JsonResponse
    {
        return response()
            ->json($payload, $status)
            ->header(self::HEADER_VERSION, static::API_VERSION)
            ->header(self::HEADER_CACHE_TAGS, implode(',', $cacheTags));
    }

    /**
     * @param  array<string, mixed>  $payload
     * @param  list<string>  $cacheTags
     */
    protected function cacheableJson(Request $request, array $payload, array $cacheTags = ['agent-delivery'], ?string $lastModifiedAt = null): JsonResponse
    {
        $validated = $payload;

        // Content with no date of its own reports the time of the request, which must not make every read look changed.
        if ($lastModifiedAt === null && is_array($validated['meta'] ?? null)) {
            unset($validated['meta']['generatedAt']);
        }

        $encodedPayload = json_encode($validated, JSON_THROW_ON_ERROR);
        // The validator includes the public-read rules, so a copy cached under older rules is never reused.
        $etag = PublicReadProjectionHeaders::etag($encodedPayload);
        $lastModifiedHeader = $lastModifiedAt !== null ? ($this->httpDate($lastModifiedAt) ?? $lastModifiedAt) : null;

        $cacheControl = $this->cacheControl();

        if ($this->requestMatchesEtag($request, $etag)) {
            $response = response()
                ->json(null, Response::HTTP_NOT_MODIFIED)
                ->header(self::HEADER_VERSION, static::API_VERSION)
                ->header(self::HEADER_CACHE_TAGS, implode(',', $cacheTags))
                ->header('Cache-Control', $cacheControl)
                ->header('ETag', $etag);

            $this->applyVariationHeaders($response);

            if ($lastModifiedHeader !== null) {
                $response->header('Last-Modified', $lastModifiedHeader);
            }

            return $response;
        }

        $response = $this->json($payload, cacheTags: $cacheTags)
            ->header('Cache-Control', $cacheControl)
            ->header('ETag', $etag);

        $this->applyVariationHeaders($response);

        if ($lastModifiedHeader !== null) {
            $response->header('Last-Modified', $lastModifiedHeader);
        }

        return $response;
    }

    /**
     * @return list<string>
     */
    protected function cacheTags(ResolvedAgentDeliveryPageData $resolved): array
    {
        $tags = ['agent-delivery'];

        if ($resolved->site instanceof Site) {
            $tags[] = 'site:' . $resolved->site->getKey();
        }

        if ($resolved->language instanceof Language) {
            $tags[] = 'language:' . $resolved->language->getKey();
        }

        if ($resolved->page instanceof Pageable) {
            $tags[] = 'page:' . $resolved->page->getKey();
        }

        return $tags;
    }

    private function cacheControl(): string
    {
        if (config('capell-agent-delivery.access_mode', 'public') === 'authenticated') {
            return 'private, no-store';
        }

        // Pages list alternates and references whose public-read eligibility can
        // change without this page changing, so shared caches must revalidate.
        if (resolve(PublicReadEligibilityState::class)->isRestricted()) {
            return PublicReadProjectionHeaders::CACHE_CONTROL;
        }

        return sprintf('public, max-age=%d', $this->cacheMaxAge());
    }

    private function cacheMaxAge(): int
    {
        $maxAge = config('capell-agent-delivery.public_pages.cache_max_age_seconds', 300);

        if (is_int($maxAge)) {
            return max(0, $maxAge);
        }

        return is_numeric($maxAge) ? max(0, (int) $maxAge) : 300;
    }

    private function applyVariationHeaders(JsonResponse $response): void
    {
        $response
            ->header(self::HEADER_CACHE_VARIATION, self::CACHE_VARIATION)
            ->setVary(['Host'], false);
    }

    private function requestMatchesEtag(Request $request, string $etag): bool
    {
        $header = $request->headers->get('If-None-Match');

        if (! is_string($header) || trim($header) === '') {
            return false;
        }

        $candidates = array_map(trim(...), explode(',', $header));

        return in_array($etag, $candidates, true) || in_array('W/' . $etag, $candidates, true);
    }

    private function httpDate(string $date): ?string
    {
        try {
            return CarbonImmutable::parse($date)->toRfc7231String();
        } catch (Throwable) {
            return null;
        }
    }
}
