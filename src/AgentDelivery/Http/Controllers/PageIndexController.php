<?php

declare(strict_types=1);

namespace Capell\AgentDelivery\Http\Controllers;

use Capell\AgentDelivery\Actions\BuildAgentDeliveryPageIndexAction;
use Capell\AgentDelivery\Actions\ResolveAgentDeliveryPageAction;
use Capell\AgentDelivery\Data\AgentDeliveryPageIndexEntryData;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

final class PageIndexController extends AbstractAgentDeliveryController
{
    private const int MAX_ENTRIES = 500;

    public function __invoke(Request $request): JsonResponse
    {
        if ($this->isNotInstalled()) {
            return $this->notFound();
        }

        $resolved = ResolveAgentDeliveryPageAction::make()->siteOf($request);

        if ($resolved->site === null || $resolved->language === null) {
            return $this->notFound();
        }

        $size = $this->size($request);
        $after = $request->query('after');
        // One more than is given, to know whether a next part exists.
        $entries = BuildAgentDeliveryPageIndexAction::run(
            $resolved->site,
            $resolved->language,
            $resolved->siteDomain,
            is_string($after) && $after !== '' ? $after : null,
            $size + 1,
        );
        $hasMore = count($entries) > $size;
        $entries = array_slice($entries, 0, $size);
        $last = end($entries);
        $latestUpdatedAt = collect($entries)
            ->map(fn (AgentDeliveryPageIndexEntryData $entry): ?string => $entry->lastUpdatedAt)
            ->filter()
            ->max();

        return $this->cacheableJson($request, [
            'data' => array_map(
                static fn (AgentDeliveryPageIndexEntryData $entry): array => $entry->toArray(),
                $entries,
            ),
            'meta' => [
                'count' => count($entries),
                'nextUrl' => $hasMore && $last !== false ? $this->nextUrl($request, $last) : null,
                'generatedAt' => $latestUpdatedAt ?? now()->toIso8601String(),
            ],
        ], cacheTags: $this->cacheTags($resolved), lastModifiedAt: $latestUpdatedAt);
    }

    private function size(Request $request): int
    {
        $limit = $request->query('limit');

        return is_string($limit) && ctype_digit($limit) && (int) $limit > 0
            ? min(self::MAX_ENTRIES, (int) $limit)
            : self::MAX_ENTRIES;
    }

    /** The same list, going on after the last page it names. */
    private function nextUrl(Request $request, AgentDeliveryPageIndexEntryData $last): string
    {
        $asked = array_filter($request->only(['url', 'locale', 'limit']), is_string(...));

        return route('capell-agent-delivery.pages.index', [...$asked, 'after' => $last->url]);
    }
}
