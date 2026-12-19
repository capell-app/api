<?php

declare(strict_types=1);

namespace Capell\AgentDelivery\Http\Controllers;

use Capell\AgentDelivery\Actions\BuildAgentDeliveryDiscoveryPayloadAction;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

final class DiscoveryController extends AbstractAgentDeliveryController
{
    public function __invoke(Request $request): JsonResponse
    {
        if ($this->isNotInstalled()) {
            return $this->notFound();
        }

        $baseUrl = rtrim($request->getSchemeAndHttpHost(), '/') . '/api/capell/agent/v1';

        return $this->cacheableJson(
            $request,
            BuildAgentDeliveryDiscoveryPayloadAction::run($baseUrl, self::CACHE_VARIATION),
        );
    }
}
