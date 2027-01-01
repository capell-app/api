<?php

declare(strict_types=1);

use Capell\Api\Actions\V1\QueueRevalidationWebhooksAction;
use Capell\Api\Data\V1\RevalidationWebhookData;
use Capell\Api\Health\ApiHealthCheck;
use Capell\Api\Jobs\DeliverRevalidationWebhookJob;
use Capell\Api\Providers\ApiServiceProvider;
use Capell\Api\Support\WebhookProcessingResult;
use Capell\Api\Support\WebhookSignature;
use Capell\Core\Events\FrontendSurrogateKeysInvalidated;
use Capell\Core\Facades\CapellCore;
use Capell\Core\Models\Language;
use Capell\Core\Models\Layout;
use Capell\Core\Models\Page;
use Capell\Core\Models\Site;
use Capell\Core\Support\PublicRead\PublicReadWithdrawalSteps;
use Capell\Core\Support\Publishing\PublishSentinel;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Testing\Fakes\QueueFake;

it('authenticates exact webhook bytes and rejects tampering expiry and replay', function (): void {
    $secret = str_repeat('a', 32);
    $body = json_encode(['id' => 'c93a0d92-e6e3-4115-85f9-d180fb8e80bd', 'event' => 'page.published'], JSON_THROW_ON_ERROR);
    $now = now()->getTimestamp();
    $signature = WebhookSignature::sign($body, $now, $secret);
    $cache = Cache::store('array');
    $process = static function (array $payload): void {};
    expect(WebhookSignature::process($body . ' ', (string) $now, $signature, $secret, $cache, $process, $now))->toBe(WebhookProcessingResult::Invalid);
    expect(WebhookSignature::process($body, (string) ($now - 301), WebhookSignature::sign($body, $now - 301, $secret), $secret, $cache, $process, $now))->toBe(WebhookProcessingResult::Invalid);
    expect(WebhookSignature::process($body, (string) $now, $signature, $secret, $cache, $process, $now))->toBe(WebhookProcessingResult::Processed);
    expect(WebhookSignature::process($body, (string) $now, $signature, $secret, $cache, $process, $now))->toBe(WebhookProcessingResult::Duplicate);
});

it('queues scoped notifications without secrets and signs the delivered bytes', function (): void {
    $secret = str_repeat('s', 32);
    config()->set('capell-api.webhooks.endpoints', [
        'agency' => ['site_id' => 10, 'url' => 'https://agency.example/revalidate', 'secret' => $secret],
        'other' => ['site_id' => 11, 'url' => 'https://other.example/revalidate', 'secret' => str_repeat('x', 32)],
    ]);
    Queue::fake();
    QueueRevalidationWebhooksAction::run('page.published', 10);
    Queue::assertPushed(DeliverRevalidationWebhookJob::class, 1);
    $queue = Queue::getFacadeRoot();
    throw_unless($queue instanceof QueueFake, LogicException::class);
    $job = $queue->pushed(DeliverRevalidationWebhookJob::class)->first();
    throw_unless($job instanceof DeliverRevalidationWebhookJob, LogicException::class);
    expect(serialize($job))->not->toContain($secret)->not->toContain('agency.example');
    Http::fake(['agency.example/*' => Http::response('', 204)]);
    $job->handle();
    Http::assertSent(function (Request $request) use ($secret): bool {
        $timestamp = $request->header('X-Capell-Timestamp')[0];

        return $request->header('X-Capell-Signature')[0] === WebhookSignature::sign($request->body(), (int) $timestamp, $secret)
            && $request->data()['event'] === 'page.published';
    });
    expect($job->tries)->toBe(5)->and($job->backoff())->toBe([10, 60, 300, 900]);
});

it('fails unsuccessful deliveries with redacted errors and honours endpoint revocation', function (): void {
    config()->set('capell-api.webhooks.endpoints.agency', ['site_id' => 1, 'url' => 'https://agency.example/revalidate', 'secret' => str_repeat('s', 32)]);
    $job = new DeliverRevalidationWebhookJob('agency', new RevalidationWebhookData('c93a0d92-e6e3-4115-85f9-d180fb8e80bd', 'v1', 'page.deleted', now()->toIso8601String(), [], ['site-1']));
    Http::fake(['agency.example/*' => Http::response('secret response body', 500)]);
    expect(fn () => $job->handle())->toThrow(RuntimeException::class, 'API webhook delivery failed.');
    config()->set('capell-api.webhooks.endpoints', []);
    $job->handle();
    Http::assertSentCount(1);
});

it('does not consume a delivery when the receiver callback fails', function (): void {
    $secret = str_repeat('r', 32);
    $body = json_encode(['id' => 'c93a0d92-e6e3-4115-85f9-d180fb8e80be'], JSON_THROW_ON_ERROR);
    $time = now()->getTimestamp();
    $signature = WebhookSignature::sign($body, $time, $secret);
    $cache = Cache::store('array');
    expect(fn (): WebhookProcessingResult => WebhookSignature::process($body, (string) $time, $signature, $secret, $cache, static function (array $payload): void {
        throw new RuntimeException('Temporary purge failure');
    }, $time))->toThrow(RuntimeException::class, 'Temporary purge failure');
    $calls = 0;
    $process = static function (array $payload) use (&$calls): void {
        $calls++;
    };
    expect(WebhookSignature::process($body, (string) $time, $signature, $secret, $cache, $process, $time))->toBe(WebhookProcessingResult::Processed);
    expect(WebhookSignature::process($body, (string) $time, $signature, $secret, $cache, $process, $time))->toBe(WebhookProcessingResult::Duplicate);
    expect($calls)->toBe(1);
});

it('reports configured webhooks using the sync driver as unhealthy', function (): void {
    config()->set('queue.default', 'sync');
    config()->set('capell-api.webhooks.endpoints.agency', ['site_id' => 1, 'url' => 'https://agency.example/revalidate', 'secret' => str_repeat('s', 32)]);

    expect((new ApiHealthCheck)->webhookConfigurationCheck()->passed)->toBeFalse();
});

it('queues date transitions with bounded delays and keeps secrets outside the job', function (): void {
    config()->set('capell-api.webhooks.endpoints.agency', ['site_id' => 1, 'url' => 'https://agency.example/revalidate', 'secret' => str_repeat('s', 32)]);
    Queue::fake();
    $at = now()->addDay();
    QueueRevalidationWebhooksAction::run('page.unpublished', 1, at: $at);
    Queue::assertPushed(DeliverRevalidationWebhookJob::class, static fn (DeliverRevalidationWebhookJob $job): bool => $job->notBefore === $at->getTimestamp() && $job->delay === 900);
});

it('keeps one message waiting for a date however often the page is saved', function (): void {
    config()->set('capell-api.webhooks.endpoints.agency', ['site_id' => 1, 'url' => 'https://agency.example/revalidate', 'secret' => str_repeat('s', 32)]);
    Queue::fake();
    $at = now()->addDay();

    foreach (range(1, 3) as $save) {
        QueueRevalidationWebhooksAction::run('page.published', 1, keys: ['site-1', 'page-7'], at: $at);
        QueueRevalidationWebhooksAction::run('page.published', 1, keys: ['site-1', 'page-7']);
    }

    $queue = Queue::getFacadeRoot();
    throw_unless($queue instanceof QueueFake, LogicException::class);
    $waitingFor = static fn (?int $moment): int => $queue
        ->pushed(DeliverRevalidationWebhookJob::class, static fn (DeliverRevalidationWebhookJob $job): bool => $job->notBefore === $moment)
        ->count();
    expect($waitingFor($at->getTimestamp()))->toBe(1)
        ->and($waitingFor(null))->toBe(3);

    QueueRevalidationWebhooksAction::run('page.published', 1, keys: ['site-1', 'page-7'], at: $at->copy()->addHour());
    QueueRevalidationWebhooksAction::run('page.published', 1, keys: ['site-1', 'page-8'], at: $at);
    QueueRevalidationWebhooksAction::run('page.unpublished', 1, keys: ['site-1', 'page-7'], at: $at);
    Queue::assertPushed(DeliverRevalidationWebhookJob::class, 7);
});

it('sends the message once when the date of a page saved several times comes', function (): void {
    config()->set('capell-api.webhooks.endpoints.agency', ['site_id' => 1, 'url' => 'https://agency.example/revalidate', 'secret' => str_repeat('s', 32)]);
    config()->set('queue.default', 'database');
    Schema::create('jobs', function (Blueprint $table): void {
        $table->id();
        $table->string('queue')->index();
        $table->longText('payload');
        $table->unsignedTinyInteger('attempts');
        $table->unsignedInteger('reserved_at')->nullable();
        $table->unsignedInteger('available_at');
        $table->unsignedInteger('created_at');
    });
    Http::fake(['agency.example/*' => Http::response('', 204)]);
    $this->freezeTime();
    $at = now()->addMinutes(40);
    $save = static fn () => QueueRevalidationWebhooksAction::run('page.published', 1, keys: ['site-1', 'page-7'], at: $at);
    $work = static fn () => Artisan::call('queue:work', ['--stop-when-empty' => true, '--sleep' => 0, '--memory' => 4096]);

    $save();
    $save();
    $this->travel(16)->minutes();
    $work();
    Http::assertNothingSent();
    $save();
    $this->travel(16)->minutes();
    $work();
    Http::assertNothingSent();
    $this->travel(16)->minutes();
    $work();

    Http::assertSentCount(1);
    expect(DB::table('jobs')->count())->toBe(0);
});

it('registers policy withdrawals for every configured endpoint site', function (): void {
    config()->set('capell-api.webhooks.endpoints', [
        'one' => ['site_id' => 1, 'url' => 'https://one.example/revalidate', 'secret' => str_repeat('s', 32)],
        'two' => ['site_id' => 2, 'url' => 'https://two.example/revalidate', 'secret' => str_repeat('t', 32)],
    ]);
    Queue::fake();
    $step = resolve(PublicReadWithdrawalSteps::class)->get('api.headless');
    expect($step)->toBeInstanceOf(Closure::class);
    throw_unless($step instanceof Closure, LogicException::class);
    $step(null);
    Queue::assertPushed(DeliverRevalidationWebhookJob::class, 2);
    Queue::assertPushed(DeliverRevalidationWebhookJob::class, static fn (DeliverRevalidationWebhookJob $job): bool => $job->payload->event === 'site.eligibility_changed' && $job->payload->surrogate_keys === ['site-2']);
});

it('revokes queued webhook delivery when the API package is disabled', function (): void {
    config()->set('capell-api.webhooks.endpoints.agency', ['site_id' => 1, 'url' => 'https://agency.example/revalidate', 'secret' => str_repeat('s', 32)]);
    $job = new DeliverRevalidationWebhookJob('agency', new RevalidationWebhookData('c93a0d92-e6e3-4115-85f9-d180fb8e80bd', 'v1', 'page.deleted', now()->toIso8601String(), [], ['site-1']));
    Queue::fake();
    Http::fake();
    // Disable through the lifecycle record that package admission reads, as production does.
    CapellCore::markPackageDisabled(ApiServiceProvider::$packageName);
    try {
        QueueRevalidationWebhooksAction::run('page.deleted', 1);
        $job->handle();
        Queue::assertNotPushed(DeliverRevalidationWebhookJob::class);
        Http::assertNothingSent();
    } finally {
        CapellCore::markPackageInstalled(ApiServiceProvider::$packageName);
    }
});

it('queues real page lifecycle transitions only after commit', function (string $transition): void {
    $this->freezeTime();
    $language = Language::factory()->english()->create();
    $site = Site::factory()->default()->create(['language_id' => $language->id]);
    $page = Page::factory()->site($site)->withTranslations($language)->create();
    config()->set('capell-api.webhooks.endpoints.agency', ['site_id' => $site->id, 'url' => 'https://agency.example/revalidate', 'secret' => str_repeat('s', 32)]);
    Queue::fake();
    $connection = $page->getConnection();
    $connection->beginTransaction();
    match ($transition) {
        'publish' => $page->update(['visible_from' => now()->subMinute(), 'visible_until' => null]),
        'draft' => $page->update(['visible_from' => PublishSentinel::draftValue()]),
        'expire' => $page->update(['visible_until' => now()->subMinute()]),
        'schedule' => $page->update(['visible_from' => now()->addDay(), 'visible_until' => now()->addDays(2)]),
        'delete' => $page->delete(),
        default => throw new InvalidArgumentException('Unknown lifecycle transition'),
    };
    Queue::assertNotPushed(DeliverRevalidationWebhookJob::class);
    $connection->commit();
    $event = match ($transition) {
        'publish' => 'page.published',
        'delete' => 'page.deleted',
        default => 'page.unpublished',
    };
    Queue::assertPushed(DeliverRevalidationWebhookJob::class, static fn (DeliverRevalidationWebhookJob $job): bool => $job->payload->event === $event
        && $job->notBefore === null && $job->payload->surrogate_keys === ['site-' . $site->id, 'page-' . $page->id]);
    if ($transition === 'schedule') {
        Queue::assertPushed(DeliverRevalidationWebhookJob::class, static fn (DeliverRevalidationWebhookJob $job): bool => $job->payload->event === 'page.published' && $job->notBefore === now()->addDay()->getTimestamp() && $job->delay === 900);
        Queue::assertPushed(DeliverRevalidationWebhookJob::class, static fn (DeliverRevalidationWebhookJob $job): bool => $job->payload->event === 'page.unpublished' && $job->notBefore === now()->addDays(2)->getTimestamp() && $job->delay === 900);
    } else {
        Queue::assertPushed(DeliverRevalidationWebhookJob::class, 1);
    }
})->with(['publish', 'draft', 'expire', 'schedule', 'delete']);

it('discards page revalidation when the authoring transaction rolls back', function (): void {
    $this->freezeTime();
    $language = Language::factory()->english()->create();
    $site = Site::factory()->default()->create(['language_id' => $language->id]);
    $page = Page::factory()->site($site)->withTranslations($language)->create();
    config()->set('capell-api.webhooks.endpoints.agency', ['site_id' => $site->id, 'url' => 'https://agency.example/revalidate', 'secret' => str_repeat('s', 32)]);
    Queue::fake();
    $connection = $page->getConnection();
    $connection->beginTransaction();

    $page->update(['visible_from' => PublishSentinel::draftValue()]);
    $connection->rollBack();
    Queue::assertNotPushed(DeliverRevalidationWebhookJob::class);
});

it('tells each site using a layout once when its sections change, and stays quiet for other layout edits', function (): void {
    $layout = Layout::factory()->create(['containers' => ['main' => ['widgets' => []]]]);
    $site = Site::factory()->create();
    Page::factory()->count(2)->site($site)->layout($layout)->create();
    config()->set('capell-api.webhooks.endpoints', [
        'uses-layout' => ['site_id' => $site->id, 'url' => 'https://one.example/revalidate', 'secret' => str_repeat('s', 32)],
        'other-site' => ['site_id' => $site->id + 1, 'url' => 'https://two.example/revalidate', 'secret' => str_repeat('t', 32)],
    ]);
    Queue::fake();

    $layout->update(['name' => 'Renamed layout']);
    Queue::assertNotPushed(DeliverRevalidationWebhookJob::class);

    $layout->update(['containers' => ['main' => ['meta' => ['hidden' => true], 'widgets' => []]]]);
    Queue::assertPushed(DeliverRevalidationWebhookJob::class, 1);
    Queue::assertPushed(DeliverRevalidationWebhookJob::class, static fn (DeliverRevalidationWebhookJob $job): bool => $job->payload->surrogate_keys === ['site-' . $site->id]);
});

it('tells each site using a layout when a widget on it hides or shows page text', function (): void {
    $layout = Layout::factory()->create();
    $site = Site::factory()->create();
    Page::factory()->count(2)->site($site)->layout($layout)->create();
    config()->set('capell-api.webhooks.endpoints', [
        'uses-layout' => ['site_id' => $site->id, 'url' => 'https://one.example/revalidate', 'secret' => str_repeat('s', 32)],
        'other-site' => ['site_id' => $site->id + 1, 'url' => 'https://two.example/revalidate', 'secret' => str_repeat('t', 32)],
    ]);
    Queue::fake();

    event(new FrontendSurrogateKeysInvalidated(['site-' . $site->id]));
    Queue::assertNotPushed(DeliverRevalidationWebhookJob::class);

    event(new FrontendSurrogateKeysInvalidated(['layout-' . $layout->id, 'site-' . $site->id]));
    Queue::assertPushed(DeliverRevalidationWebhookJob::class, 1);
    Queue::assertPushed(DeliverRevalidationWebhookJob::class, static fn (DeliverRevalidationWebhookJob $job): bool => $job->payload->surrogate_keys === ['site-' . $site->id]);
});
