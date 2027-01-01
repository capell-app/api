<?php

declare(strict_types=1);

use Capell\AgentDelivery\Contracts\AgentDeliveryAccessPolicyContributor;
use Capell\AgentDelivery\Tests\AgentDeliveryTestCase;
use Capell\Core\Actions\PublicRead\RecordPublicReadEligibilityChangeAction;
use Capell\Core\Contracts\PublicRead\EvaluatesPublicPageReadCandidatesIndividually;
use Capell\Core\Contracts\PublicRead\PublicPageReadEligibility;
use Capell\Core\Contracts\PublicRead\SchedulesPublicReadTransitions;
use Capell\Core\Data\PublicRead\PublicPageReadCandidateData;
use Capell\Core\Database\Factories\UserFactory;
use Capell\Core\Models\Language;
use Capell\Core\Models\Page;
use Capell\Core\Models\PageUrl;
use Capell\Core\Models\Site;
use Capell\Core\Models\SiteDomain;
use Capell\Core\Support\PublicRead\PublicPageReadEligibilityRegistry;
use Carbon\CarbonImmutable;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\URL;
use Illuminate\Support\Sleep;
use Illuminate\Testing\TestResponse;

use function Pest\Laravel\getJson;

uses(AgentDeliveryTestCase::class);

it('leaves pages an anonymous visitor may not read out of the page index', function (): void {
    [, , $language, $site] = createIndexTestPage('/guides/start', ['title' => 'Public guide']);
    createIndexTestPage('/members/handbook', ['title' => 'Members-only handbook'], site: $site, language: $language);
    resolve(PublicPageReadEligibilityRegistry::class)->register(new class implements PublicPageReadEligibility
    {
        use EvaluatesPublicPageReadCandidatesIndividually;

        public function key(): string
        {
            return 'test-restriction';
        }

        public function isPubliclyReadable(PublicPageReadCandidateData $candidate): bool
        {
            return ! str_contains($candidate->url, '/members/');
        }
    });

    $data = getJson(indexTestUrl('capell-agent-delivery.pages.index'))->assertOk()->json('data');

    throw_unless(is_array($data), RuntimeException::class, 'Expected page index data to be an array.');

    $canonicalUrls = collect(array_values($data))->pluck('canonicalUrl');

    expect($canonicalUrls)->toContain('http://example.com/guides/start')
        ->not->toContain('http://example.com/members/handbook');
});

it('leaves a page its owner keeps out of search engines out of the page index', function (): void {
    [, , $language, $site] = createIndexTestPage('/guides/start');
    createIndexTestPage('/staff-notes', ['pageMeta' => ['robots' => ['noindex']]], site: $site, language: $language);
    createIndexTestPage('/price-draft', ['meta' => ['robots' => ['noindex']]], site: $site, language: $language);

    $listed = indexCanonicalUrls(getJson(indexTestUrl('capell-agent-delivery.pages.index'))->assertOk()->json('data'));

    expect($listed)->toContain('http://example.com/guides/start')
        ->not->toContain('http://example.com/staff-notes')
        ->not->toContain('http://example.com/price-draft');
});

it('keeps a page in the index of the languages its owner leaves open', function (): void {
    [$german, $page, $germanLanguage, $site] = createIndexTestPage('/preise', ['meta' => ['robots' => ['noindex']]], language: Language::factory()->state(['code' => 'de', 'locale' => 'de'])->create());
    $english = Language::factory()->english()->create();
    SiteDomain::factory()->site($site)->language($english)->create(['domain' => 'english.example.com', 'path' => null, 'scheme' => null, 'default' => false]);
    $page->translations()->create(['language_id' => $english->id, 'title' => 'Prices', 'content' => '<p>Our prices.</p>', 'meta' => []]);
    PageUrl::factory()->site($site)->language($english)->page($page)->create(['url' => '/prices']);

    $inGerman = indexCanonicalUrls(getJson(indexTestUrl('capell-agent-delivery.pages.index'))->assertOk()->json('data'));
    $inEnglish = indexCanonicalUrls(getJson(indexTestUrl('capell-agent-delivery.pages.index', host: 'english.example.com'))->assertOk()->json('data'));

    expect($inGerman)->not->toContain('http://example.com' . $german->url)
        ->and($inEnglish)->toContain('http://english.example.com/prices');
});

it('gives the page index in parts that together name every page once', function (): void {
    [, , $language, $site] = createIndexTestPage('/page-1');

    foreach (['/page-2', '/page-3', '/page-4', '/page-5'] as $url) {
        createIndexTestPage($url, site: $site, language: $language);
    }

    createIndexTestPage('/page-2-kept-out', ['pageMeta' => ['robots' => ['noindex']]], site: $site, language: $language);
    $whole = indexCanonicalUrls(getJson(indexTestUrl('capell-agent-delivery.pages.index'))->assertOk()->assertJsonPath('meta.nextUrl', null)->json('data'));

    $address = indexTestUrl('capell-agent-delivery.pages.index', ['limit' => 2]);
    $named = [];

    for ($part = 0; is_string($address) && $part < 20; $part++) {
        $response = getJson($address)->assertOk()->assertDontSee('kept-out', false);
        $urls = indexCanonicalUrls($response->json('data'));
        expect(count($urls))->toBeLessThanOrEqual(2);
        $named = [...$named, ...$urls];
        $address = $response->json('meta.nextUrl');
    }

    expect($address)->toBeNull()
        ->and($named)->toBe($whole)
        ->toContain('http://example.com/page-1', 'http://example.com/page-5');
});

it('keeps the language and the domain path in the address of the next part', function (): void {
    $french = Language::factory()->state(['code' => 'fr', 'locale' => 'fr'])->create();
    [, , , $site] = createIndexTestPage('/un', language: $french);
    createIndexTestPage('/deux', site: $site, language: $french);

    $next = getJson(indexTestUrl('capell-agent-delivery.pages.index', ['limit' => 1, 'locale' => 'fr', 'url' => '/un']))->assertOk()->json('meta.nextUrl');
    parse_str((string) parse_url(is_string($next) ? $next : '', PHP_URL_QUERY), $query);

    expect($query)->toMatchArray(['locale' => 'fr', 'url' => '/un', 'limit' => '1']);
});

it('judges every indexed page on the domain the index is served from', function (): void {
    [, , $language, $site] = createIndexTestPage('/guides/start', ['title' => 'Public guide']);
    createIndexTestPage('/guides/only-hidden-on-b', ['title' => 'Hidden on the second domain'], site: $site, language: $language);
    SiteDomain::factory()->site($site)->language($language)->create(['domain' => 'second.example.com', 'path' => null, 'scheme' => null, 'default' => false]);
    resolve(PublicPageReadEligibilityRegistry::class)->register(new class implements PublicPageReadEligibility
    {
        use EvaluatesPublicPageReadCandidatesIndividually;

        public function key(): string
        {
            return 'second-domain-restriction';
        }

        public function isPubliclyReadable(PublicPageReadCandidateData $candidate): bool
        {
            return ! str_starts_with($candidate->url, 'http://second.example.com/guides/only-hidden-on-b');
        }
    });

    $onFirst = indexCanonicalUrls(getJson(indexTestUrl('capell-agent-delivery.pages.index'))->assertOk()->json('data'));
    $onSecond = indexCanonicalUrls(getJson(indexTestUrl('capell-agent-delivery.pages.index', host: 'second.example.com'))->assertOk()->json('data'));

    expect($onFirst)->toContain('http://example.com/guides/only-hidden-on-b')
        ->and($onSecond)->toContain('http://second.example.com/guides/start')
        ->not->toContain('http://second.example.com/guides/only-hidden-on-b')
        ->and(array_filter($onSecond, static fn (string $url): bool => ! str_starts_with($url, 'http://second.example.com/')))->toBeEmpty();
});

it('lists agent-delivery pages for the resolved site and language', function (): void {
    [$firstUrl, $firstPage, $language, $site] = createIndexTestPage('/first-page', [
        'title' => 'First Page',
        'content' => '<p>First public body.</p>',
    ]);
    createIndexTestPage('/second-page', [
        'title' => 'Second Page',
        'content' => '<p>Second public body.</p>',
    ], site: $site, language: $language);
    createIndexTestPage('/excluded-page', [
        'title' => 'Excluded Page',
        'content' => '<p>Excluded body.</p>',
        'pageMeta' => ['agent_delivery' => ['enabled' => false]],
    ], site: $site, language: $language);

    $response = getJson(indexTestUrl('capell-agent-delivery.pages.index'))
        ->assertOk()
        ->assertHeader('X-Capell-Agent-Delivery-Variation', 'site,language,url,page')
        ->assertHeader('Cache-Control', 'max-age=300, public')
        ->assertHeader('Vary', 'Host')
        ->assertHeader('ETag');

    $data = $response->json('data');

    throw_unless(is_array($data), RuntimeException::class, 'Expected page index data to be an array.');

    $firstEntry = collect(array_values($data))
        ->firstWhere('canonicalUrl', 'http://example.com/first-page');

    throw_unless(is_array($firstEntry), RuntimeException::class, 'Expected first page entry to be present.');

    $canonicalUrls = collect(array_values($data))->pluck('canonicalUrl');

    expect($canonicalUrls)
        ->toContain('http://example.com/first-page')
        ->toContain('http://example.com/second-page')
        ->not->toContain('http://example.com/excluded-page')
        ->and($firstEntry['url'] ?? null)->toBe($firstUrl->url)
        ->and($firstEntry['language'] ?? null)->toBe('en')
        ->and($firstEntry['lastUpdatedAt'] ?? null)->toBe($firstPage->updated_at?->toIso8601String())
        ->and($firstEntry['manifestUrl'] ?? null)->toBe('http://example.com/api/capell/agent/v1/pages/manifest?url=%2Ffirst-page&locale=en')
        ->and($response->json('meta.count'))->toBe($canonicalUrls->count());
});

it('returns a 304 response when page index etag matches', function (): void {
    createIndexTestPage('/cache-index');

    $response = getJson(indexTestUrl('capell-agent-delivery.pages.index'))
        ->assertOk()
        ->assertHeader('ETag');

    getJson(indexTestUrl('capell-agent-delivery.pages.index'), [
        'If-None-Match' => indexResponseHeader($response, 'ETag'),
    ])
        ->assertStatus(304)
        ->assertHeader('ETag', indexResponseHeader($response, 'ETag'))
        ->assertHeader('X-Capell-Agent-Delivery-Variation', 'site,language,url,page')
        ->assertHeader('Vary', 'Host');
});

it('requires authentication and disables shared storage in authenticated mode', function (): void {
    config(['capell-agent-delivery.access_mode' => 'authenticated', 'capell-agent-delivery.access_ability' => 'read-agent-delivery']);
    Gate::define('read-agent-delivery', static fn (): bool => true);
    createIndexTestPage('/authenticated-index');

    getJson(indexTestUrl('capell-agent-delivery.pages.index'))->assertUnauthorized();

    test()->actingAs(UserFactory::new()->create());

    getJson(indexTestUrl('capell-agent-delivery.pages.index'))
        ->assertOk()
        ->assertHeader('Cache-Control', 'no-store, private');
});

it('refuses a signed-in account the configured ability does not allow in authenticated mode', function (): void {
    config(['capell-agent-delivery.access_mode' => 'authenticated', 'capell-agent-delivery.access_ability' => 'read-agent-delivery']);
    Gate::define('read-agent-delivery', static fn (): bool => false);
    createIndexTestPage('/authenticated-index');

    test()->actingAs(UserFactory::new()->create());

    getJson(indexTestUrl('capell-agent-delivery.pages.index'))->assertForbidden();
});

it('refuses every request in authenticated mode until an ability is configured', function (): void {
    config(['capell-agent-delivery.access_mode' => 'authenticated', 'capell-agent-delivery.access_ability' => null]);
    createIndexTestPage('/authenticated-index');

    test()->actingAs(UserFactory::new()->create());

    getJson(indexTestUrl('capell-agent-delivery.pages.index'))->assertStatus(503);
});

it('resolves a locale the site is not served in like a missing page', function (): void {
    $english = Language::factory()->english()->create();
    Language::factory()->state(['code' => 'de', 'locale' => 'de'])->create();
    createIndexTestPage('/guide', ['title' => 'English Page'], language: $english);

    getJson(indexTestUrl('capell-agent-delivery.pages.manifest', ['url' => '/guide', 'locale' => 'de']))->assertNotFound();
});

it('fails closed when an access policy contributor denies delivery', function (): void {
    $contributor = new class implements AgentDeliveryAccessPolicyContributor
    {
        public function allows(Request $request): bool
        {
            return false;
        }
    };
    app()->instance($contributor::class, $contributor);
    app()->tag($contributor::class, AgentDeliveryAccessPolicyContributor::TAG);

    getJson(indexTestUrl('capell-agent-delivery.pages.index'))->assertForbidden();
});

it('resolves manifests for a requested locale override', function (): void {
    $english = Language::factory()->english()->create();
    $french = Language::factory()->state(['code' => 'fr', 'locale' => 'fr'])->create();
    $site = Site::factory()->default()->create(['language_id' => $english->id]);
    SiteDomain::factory()->site($site)->language($english)->create([
        'domain' => 'example.com',
        'path' => null,
        'scheme' => null,
    ]);
    SiteDomain::factory()->site($site)->language($french)->create([
        'domain' => 'example.com',
        'path' => '/fr',
        'scheme' => null,
    ]);

    $page = Page::factory()
        ->site($site)
        ->published()
        ->withTranslations([$english, $french], [
            $english->id => [
                'title' => 'English Page',
                'content' => '<p>English body.</p>',
                'meta' => ['description' => 'English summary'],
            ],
            $french->id => [
                'title' => 'French Page',
                'content' => '<p>French body.</p>',
                'meta' => ['description' => 'French summary'],
            ],
        ])
        ->create();

    PageUrl::factory()->site($site)->language($english)->page($page)->create(['url' => '/guide']);
    $frenchPageUrl = PageUrl::factory()->site($site)->language($french)->page($page)->create(['url' => '/guide']);

    expect($frenchPageUrl->siteDomain)->toBeInstanceOf(SiteDomain::class);

    getJson(indexTestUrl('capell-agent-delivery.pages.manifest', ['url' => '/guide', 'locale' => 'fr']))
        ->assertOk()
        ->assertJsonPath('data.language', 'fr')
        ->assertJsonPath('data.title', 'French Page')
        ->assertJsonPath('data.summary', 'French summary')
        ->assertJsonPath('data.canonicalUrl', 'http://example.com/fr/guide');
});

it('keeps manifest query count under the frontend budget for a normal page', function (): void {
    [$pageUrl] = createIndexTestPage('/budget-page');

    // Fixture saves queue graph/cache maintenance through Laravel's deferred
    // callback queue. Drain that setup work before measuring the public route.
    defer()->invoke();

    DB::flushQueryLog();
    DB::enableQueryLog();

    getJson(indexTestUrl('capell-agent-delivery.pages.manifest', ['url' => $pageUrl->url]))
        ->assertOk();

    $queryCount = count(DB::getQueryLog());
    DB::disableQueryLog();

    expect($queryCount)->toBeLessThanOrEqual(20);
});

/**
 * @param  array<string, mixed>  $translation
 * @return array{0: PageUrl, 1: Page, 2: Language, 3: Site}
 */
function createIndexTestPage(string $url, array $translation = [], ?Site $site = null, ?Language $language = null): array
{
    $language ??= Language::factory()->english()->create();
    $site ??= Site::factory()->default()->create(['language_id' => $language->id]);

    if (! SiteDomain::query()->where('site_id', $site->id)->where('language_id', $language->id)->exists()) {
        SiteDomain::factory()
            ->site($site)
            ->language($language)
            ->create([
                'domain' => 'example.com',
                'path' => null,
                'scheme' => null,
            ]);
    }

    $page = Page::factory()
        ->site($site)
        ->meta($translation['pageMeta'] ?? [])
        ->published()
        ->withTranslations($language, [
            'title' => $translation['title'] ?? 'Published Page',
            'content' => $translation['content'] ?? '<p>Published content</p>',
            'meta' => $translation['meta'] ?? ['description' => 'Published summary'],
        ])
        ->create();

    $pageUrl = PageUrl::factory()
        ->site($site)
        ->language($language)
        ->page($page)
        ->create(['url' => $url]);

    return [$pageUrl, $page, $language, $site];
}

/**
 * @param  array<string, mixed>  $parameters
 */
function indexTestUrl(string $routeName, array $parameters = [], string $host = 'example.com'): string
{
    URL::useOrigin('http://' . $host);

    return route($routeName, $parameters);
}

/**
 * @template TResponse of \Symfony\Component\HttpFoundation\Response
 *
 * @param  TestResponse<TResponse>  $response
 */
function indexResponseHeader(TestResponse $response, string $header): string
{
    $value = $response->baseResponse->headers->get($header);

    return is_string($value) ? $value : '';
}

it('lets no cache keep the page index past the next public-read transition and changes its validator with the rules', function (): void {
    createIndexTestPage('/first-page', ['title' => 'First Page', 'content' => '<p>First public body.</p>']);
    agentIndexScheduledRules(120);

    $first = getJson(indexTestUrl('capell-agent-delivery.pages.index'))->assertOk();
    $directives = agentIndexScheduledRulesDirectives($first->headers->get('Cache-Control'));
    $etag = (string) $first->headers->get('ETag');

    expect(($directives['no-cache'] ?? false) === true || ($directives['max-age'] ?? PHP_INT_MAX) <= 120)->toBeTrue()
        ->and($directives['s-maxage'] ?? 0)->toBeLessThanOrEqual(120)
        ->and($etag)->not->toBe('');

    // Revalidate in a later wall-clock second without freezing time: a validator that moved with the clock would
    // turn every client revalidation across a second boundary into a full 200.
    Sleep::usleep(1_000_000 - (int) (microtime(true) * 1_000_000) % 1_000_000 + 50_000);
    $revalidated = getJson(indexTestUrl('capell-agent-delivery.pages.index'), ['If-None-Match' => $etag]);
    $revalidated->assertStatus(304);

    expect(indexResponseHeader($revalidated, 'ETag'))->toBe($etag);

    RecordPublicReadEligibilityChangeAction::run('test');
    app()->forgetScopedInstances();

    getJson(indexTestUrl('capell-agent-delivery.pages.index'), ['If-None-Match' => $etag])->assertOk();
});

/** Rules whose next public-read transition is $seconds from now. */
function agentIndexScheduledRules(int $seconds): void
{
    resolve(PublicPageReadEligibilityRegistry::class)->register(new class($seconds) implements PublicPageReadEligibility, SchedulesPublicReadTransitions
    {
        use EvaluatesPublicPageReadCandidatesIndividually;

        private CarbonImmutable $transition;

        public function __construct(int $seconds)
        {
            // A real schedule names a fixed instant; it does not move forward every time it is asked.
            $this->transition = CarbonImmutable::now()->addSeconds($seconds);
        }

        public function key(): string
        {
            return 'scheduled-feed-test';
        }

        public function isPubliclyReadable(PublicPageReadCandidateData $candidate): bool
        {
            return true;
        }

        public function nextPublicReadTransitionAfter(CarbonImmutable $now, ?int $siteId = null): CarbonImmutable
        {
            return $this->transition;
        }
    });
}

/** @return array<string, int|true> */
function agentIndexScheduledRulesDirectives(?string $header): array
{
    $directives = [];

    foreach (array_filter(array_map(trim(...), explode(',', (string) $header))) as $directive) {
        [$name, $value] = array_pad(explode('=', $directive, 2), 2, null);
        $directives[mb_strtolower((string) $name)] = $value === null ? true : (int) $value;
    }

    return $directives;
}

/**
 * @return list<string>
 */
function indexCanonicalUrls(mixed $data): array
{
    throw_unless(is_array($data), RuntimeException::class, 'Expected page index data to be an array.');

    return array_values(array_map(static fn (mixed $entry): string => is_array($entry) && is_string($entry['canonicalUrl'] ?? null) ? $entry['canonicalUrl'] : '', $data));
}
