<?php

declare(strict_types=1);

namespace Capell\Api\Listeners;

use Capell\Api\Actions\V1\QueueRevalidationWebhooksAction;
use Capell\Core\Events\FrontendSurrogateKeysInvalidated;
use Capell\Core\Models\Layout;
use Capell\Core\Models\Page;
use Illuminate\Support\Facades\DB;

/** Hiding or showing a section changes the text the API returns for every page on the layout. */
final class QueueLayoutRevalidation
{
    public function handle(Layout $layout): void
    {
        if (! $layout->wasChanged('containers')) {
            return;
        }

        $this->revalidate([$layout->getKey()]);
    }

    /** A widget that expires or is switched off hides text too, and names the layouts it is on. */
    public function handleKeys(FrontendSurrogateKeysInvalidated $event): void
    {
        $layoutIds = [];

        foreach ($event->surrogateKeys as $key) {
            if (preg_match('/^layout-(\d+)$/D', $key, $matches) === 1) {
                $layoutIds[] = (int) $matches[1];
            }
        }

        if ($layoutIds !== []) {
            $this->revalidate($layoutIds);
        }
    }

    /** @param  list<mixed>  $layoutIds */
    private function revalidate(array $layoutIds): void
    {
        DB::afterCommit(static function () use ($layoutIds): void {
            // One purge for each site: a shared layout can hold more pages than a payload should name.
            $siteIds = Page::query()
                ->whereIn('layout_id', $layoutIds)
                ->distinct()
                ->pluck('site_id');

            foreach (array_filter($siteIds->all(), is_int(...)) as $siteId) {
                QueueRevalidationWebhooksAction::run('page.published', $siteId, keys: ['site-' . $siteId]);
            }
        });
    }
}
