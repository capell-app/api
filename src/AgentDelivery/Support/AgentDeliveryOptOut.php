<?php

declare(strict_types=1);

namespace Capell\AgentDelivery\Support;

use Capell\Core\Support\PublicRead\RobotsDirectives;

/**
 * Whether the details of a page or of its translation keep it from AI tools: by a mark of their own, or because search
 * engines are asked to leave it out. The second is the choice an owner has on the page's SEO settings.
 */
final class AgentDeliveryOptOut
{
    /**
     * @param  array<array-key, mixed>  $meta
     */
    public static function applies(array $meta): bool
    {
        $agentDelivery = $meta['agent_delivery'] ?? null;

        if (is_array($agentDelivery) && (($agentDelivery['enabled'] ?? null) === false || ($agentDelivery['exclude'] ?? null) === true)) {
            return true;
        }

        $robots = $meta['robots'] ?? null;

        return RobotsDirectives::keepOut($robots) || in_array('noai', RobotsDirectives::read($robots), true);
    }
}
