<?php

declare(strict_types=1);

use Capell\AgentDelivery\Actions\AnalyzeAgentDeliveryChunkBudgetAction;
use Capell\AgentDelivery\Actions\BuildAgentDeliveryChunksAction;
use Capell\AgentDelivery\Actions\BuildAgentDeliveryDiscoveryPayloadAction;
use Capell\AgentDelivery\Actions\BuildAgentDeliveryPageIndexAction;
use Capell\AgentDelivery\Contracts\AgentDeliveryChunkContributor;
use Capell\AgentDelivery\Data\AgentDeliveryChunkData;
use Capell\AgentDelivery\Data\AgentDeliveryPageData;
use Capell\AgentDelivery\Data\AgentDeliveryPageIndexEntryData;
use Capell\AgentDelivery\Support\AgentDeliveryRegistry;
use Capell\AgentDelivery\Tests\AgentDeliveryTestCase;
use Capell\Core\Contracts\Pageable;
use Capell\Core\Enums\UrlTypeEnum;
use Capell\Core\Models\Language;
use Capell\Core\Models\Page;
use Capell\Core\Models\PageUrl;
use Capell\Core\Models\Site;
use Capell\Core\Models\SiteDomain;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\URL;

uses(AgentDeliveryTestCase::class);

it('analyzes agent delivery chunk budget warnings directly', function (): void {
    config()->set('capell-agent-delivery.public_pages.chunk_target_words', 3);
    config()->set('capell-agent-delivery.public_pages.chunk_max_recommended_chunks', 1);

    $budget = AnalyzeAgentDeliveryChunkBudgetAction::run([
        new AgentDeliveryChunkData('short', 'Short', 'https://example.test#short', null, 'one two', 1),
        new AgentDeliveryChunkData('long', 'Long', 'https://example.test#long', null, 'one two three four', 2),
    ]);

    expect($budget->chunkCount)->toBe(2)
        ->and($budget->targetWords)->toBe(3)
        ->and($budget->maxRecommendedChunks)->toBe(1)
        ->and($budget->maxChunkWords)->toBe(4)
        ->and($budget->overTargetChunks)->toBe(1)
        ->and($budget->isWithinBudget)->toBeFalse()
        ->and($budget->warnings)->toBe([
            'chunk_count_exceeds_recommended_max',
            'chunk_body_exceeds_target_words',
        ]);
});

it('builds agent delivery discovery payloads directly', function (): void {
    $payload = BuildAgentDeliveryDiscoveryPayloadAction::run(
        'https://example.test/api/capell/agent/v1/',
        'site,language,url,page',
    );

    expect($payload['data'])->toBe([
        'type' => 'capell-agent-delivery-discovery',
        'version' => 'v1',
        'capabilities' => [
            'public-page-index',
            'public-page-manifest',
            'public-page-chunks',
        ],
        'endpoints' => [
            [
                'rel' => 'index',
                'method' => 'GET',
                'url' => 'https://example.test/api/capell/agent/v1/pages',
                'accept' => 'application/json',
            ],
            [
                'rel' => 'manifest',
                'method' => 'GET',
                'urlTemplate' => 'https://example.test/api/capell/agent/v1/pages/manifest{?url,locale}',
                'accept' => 'application/json',
            ],
            [
                'rel' => 'chunks',
                'method' => 'GET',
                'urlTemplate' => 'https://example.test/api/capell/agent/v1/pages/chunks{?url,locale}',
                'accept' => 'application/json',
            ],
        ],
        'cacheVariation' => 'site,language,url,page',
    ])
        ->and(data_get($payload, 'meta.generatedAt'))->toBeString()->not->toBeEmpty();
});

it('builds default agent delivery chunks from page headings and configured overlap', function (): void {
    config()->set('capell-agent-delivery.public_pages.chunk_target_words', 4);
    config()->set('capell-agent-delivery.public_pages.chunk_overlap_words', 1);

    [$page, $site, $language] = createAgentDeliveryActionPage();
    $delivery = agentDeliveryPageData([
        'body' => 'Overview one two three four five Details six seven eight nine',
        'headings' => ['Example Page', 'Overview', 'Details'],
        'references' => [['title' => 'Reference', 'url' => 'https://example.test/reference']],
    ]);

    $chunks = BuildAgentDeliveryChunksAction::run($page, $site, $language, $delivery);

    expect($chunks)->toHaveCount(4)
        ->and($chunks[0]->id)->toBe('overview')
        ->and($chunks[0]->heading)->toBe('Overview')
        ->and($chunks[0]->body)->toBe('Overview one two three')
        ->and($chunks[0]->references)->toBe($delivery->references)
        ->and($chunks[0]->dependsOn)->toBe(['url:https://example.test/example'])
        ->and($chunks[1]->heading)->toBe('Overview 2')
        ->and($chunks[1]->body)->toBe('three four five')
        ->and($chunks[2]->id)->toBe('details')
        ->and($chunks[2]->body)->toBe('Details six seven eight')
        ->and($chunks[3]->heading)->toBe('Details 2')
        ->and($chunks[3]->body)->toBe('eight nine');
});

it('uses registered agent delivery contributor chunks before default chunks', function (): void {
    [$page, $site, $language] = createAgentDeliveryActionPage();

    resolve(AgentDeliveryRegistry::class)->registerChunkContributor(new class implements AgentDeliveryChunkContributor
    {
        /**
         * @param  Pageable<Model>  $page
         * @return list<AgentDeliveryChunkData>
         */
        public function chunks(Pageable $page, Site $site, Language $language): array
        {
            return [
                new AgentDeliveryChunkData('contributor', 'Contributor', 'https://example.test#contributor', null, 'Contributor body', 10),
            ];
        }
    });

    $chunks = BuildAgentDeliveryChunksAction::run($page, $site, $language, agentDeliveryPageData([
        'body' => 'Default body should not be used.',
    ]));

    expect($chunks)->toHaveCount(1)
        ->and($chunks[0]->id)->toBe('contributor')
        ->and($chunks[0]->body)->toBe('Contributor body');
});

it('keeps text under its own heading when an earlier sentence holds the words of a later heading', function (): void {
    [$page, $site, $language] = createAgentDeliveryActionPage();

    $chunks = BuildAgentDeliveryChunksAction::run($page, $site, $language, agentDeliveryPageData([
        'body' => 'About us Our prices are fair and Delivery is free. Prices From ten pounds. Delivery Within two days.',
        'headings' => ['Example Page', 'About us', 'Prices', 'Delivery'],
    ]));

    expect(array_map(static fn (AgentDeliveryChunkData $chunk): array => [$chunk->heading, $chunk->body], $chunks))->toBe([
        ['About us', 'About us Our prices are fair and Delivery is free.'],
        ['Prices', 'Prices From ten pounds.'],
        ['Delivery', 'Delivery Within two days.'],
    ]);
});

it('gives two sections that share a heading distinct chunk ids and anchors', function (): void {
    [$page, $site, $language] = createAgentDeliveryActionPage();

    $chunks = BuildAgentDeliveryChunksAction::run($page, $site, $language, agentDeliveryPageData([
        'body' => 'Questions first answer Questions second answer',
        'headings' => ['Example Page', 'Questions', 'Questions'],
    ]));

    $ids = array_map(static fn (AgentDeliveryChunkData $chunk): string => $chunk->id, $chunks);
    $anchors = array_map(static fn (AgentDeliveryChunkData $chunk): string => (string) strstr($chunk->sourceUrl, '#'), $chunks);

    expect($chunks)->not->toBeEmpty()
        ->and(array_unique($ids))->toBe($ids)
        ->and(array_unique($anchors))->toBe($anchors)
        ->and($chunks[0]->contentTrust)->toBe(AgentDeliveryChunkData::TRUST_EDITORIAL);
});

it('filters default and contributor chunks that carry an authoring address or a secret key', function (): void {
    [$page, $site, $language] = createAgentDeliveryActionPage();

    $defaults = BuildAgentDeliveryChunksAction::run($page, $site, $language, agentDeliveryPageData([
        'body' => 'Overview Edit this at https://example.test/admin/pages/4 now.',
        'headings' => ['Example Page', 'Overview'],
    ]));

    resolve(AgentDeliveryRegistry::class)->registerChunkContributor(new class implements AgentDeliveryChunkContributor
    {
        /**
         * @param  Pageable<Model>  $page
         * @return list<AgentDeliveryChunkData>
         */
        public function chunks(Pageable $page, Site $site, Language $language): array
        {
            return [
                new AgentDeliveryChunkData('leak', 'Leak', 'https://example.test#leak', null, 'Use key sk-' . 'live1234567890abcdef to call it.', 1),
                new AgentDeliveryChunkData('desk', 'Desk', 'https://example.test#desk', null, 'The desk-lamp is task-based lighting.', 2, contentTrust: AgentDeliveryChunkData::TRUST_UNTRUSTED),
            ];
        }
    });

    $contributed = BuildAgentDeliveryChunksAction::run($page, $site, $language, agentDeliveryPageData());

    expect($defaults)->toBe([])
        ->and($contributed)->toHaveCount(1)
        ->and($contributed[0]->id)->toBe('desk')
        ->and($contributed[0]->contentTrust)->toBe(AgentDeliveryChunkData::TRUST_UNTRUSTED)
        ->and($contributed[0]->toArray())->toHaveKey('contentTrust', 'untrusted');
});

it('builds a filtered and ordered agent delivery page index directly', function (): void {
    URL::useOrigin('https://agent.example.test');

    $language = Language::factory()->english()->create();
    $site = Site::factory()->default()->create(['language_id' => $language->id]);
    SiteDomain::factory()->site($site)->language($language)->create([
        'domain' => 'agent.example.test',
        'path' => null,
        'scheme' => 'https',
    ]);

    createAgentDeliveryIndexedPage('/z-page', $site, $language);
    createAgentDeliveryIndexedPage('/a-page', $site, $language);
    createAgentDeliveryIndexedPage('/excluded', $site, $language, pageMeta: ['robots' => ['noai']]);
    createAgentDeliveryIndexedPage('/redirect', $site, $language, pageUrlAttributes: ['type' => UrlTypeEnum::Redirect]);
    createAgentDeliveryIndexedPage('/disabled', $site, $language, pageUrlAttributes: ['status' => false]);

    $entries = BuildAgentDeliveryPageIndexAction::run($site, $language);

    $fixtureEntries = collect($entries)
        ->filter(static fn (AgentDeliveryPageIndexEntryData $entry): bool => in_array($entry->url, [
            '/a-page',
            '/disabled',
            '/excluded',
            '/redirect',
            '/z-page',
        ], true))
        ->values();
    $firstEntry = $fixtureEntries->first();

    throw_unless($firstEntry instanceof AgentDeliveryPageIndexEntryData, RuntimeException::class, 'Expected a page index entry.');

    expect($fixtureEntries)->toHaveCount(2)
        ->and($fixtureEntries->map(static fn (AgentDeliveryPageIndexEntryData $entry): string => $entry->url)->all())->toBe(['/a-page', '/z-page'])
        ->and($firstEntry->canonicalUrl)->toBe('https://agent.example.test/a-page')
        ->and($firstEntry->language)->toBe('en')
        ->and($firstEntry->manifestUrl)->toBe('http://agent.example.test/api/capell/agent/v1/pages/manifest?url=%2Fa-page&locale=en')
        ->and($firstEntry->chunksUrl)->toBe('http://agent.example.test/api/capell/agent/v1/pages/chunks?url=%2Fa-page&locale=en');
});

/**
 * @return array{0: Page, 1: Site, 2: Language}
 */
function createAgentDeliveryActionPage(): array
{
    $language = Language::factory()->english()->create();
    $site = Site::factory()->default()->create(['language_id' => $language->id]);
    SiteDomain::factory()->site($site)->language($language)->create([
        'domain' => 'agent-delivery.example.test',
        'path' => null,
        'scheme' => 'https',
    ]);
    $page = Page::factory()
        ->site($site)
        ->published()
        ->withTranslations($language, [
            'title' => 'Example Page',
            'content' => '<p>Example body.</p>',
        ])
        ->create();

    return [$page, $site, $language];
}

/**
 * @param  array<string, mixed>  $overrides
 */
function agentDeliveryPageData(array $overrides = []): AgentDeliveryPageData
{
    return AgentDeliveryPageData::from(array_replace([
        'canonicalUrl' => 'https://example.test/example',
        'url' => '/example',
        'language' => 'en',
        'alternates' => [],
        'title' => 'Example Page',
        'headings' => ['Example Page'],
        'summary' => 'Example summary',
        'body' => 'Example body',
        'metadata' => [],
        'references' => [],
        'publishedAt' => null,
        'lastUpdatedAt' => null,
        'relatedUrls' => [],
        'schema' => [],
    ], $overrides));
}

/**
 * @param  array<string, mixed>  $pageMeta
 * @param  array<string, mixed>  $pageUrlAttributes
 */
function createAgentDeliveryIndexedPage(
    string $url,
    Site $site,
    Language $language,
    array $pageMeta = [],
    array $pageUrlAttributes = [],
): PageUrl {
    $page = Page::factory()
        ->site($site)
        ->meta($pageMeta)
        ->published()
        ->withTranslations($language, [
            'title' => 'Indexed Page',
            'content' => '<p>Indexed body.</p>',
        ])
        ->create();

    return PageUrl::factory()
        ->site($site)
        ->language($language)
        ->page($page)
        ->create([
            'url' => $url,
            ...$pageUrlAttributes,
        ]);
}
