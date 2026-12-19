<?php

declare(strict_types=1);

namespace Capell\AgentDelivery\Actions;

use Lorisleiva\Actions\Concerns\AsFake;
use Lorisleiva\Actions\Concerns\AsObject;

/**
 * @method static array<string, mixed> run(string $baseUrl, string $cacheVariation)
 */
final class BuildAgentDeliveryDiscoveryPayloadAction
{
    use AsFake;
    use AsObject;

    /**
     * @return array<string, mixed>
     */
    public function handle(string $baseUrl, string $cacheVariation): array
    {
        $baseUrl = rtrim($baseUrl, '/');

        return [
            'data' => [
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
                        'url' => $baseUrl . '/pages',
                        'accept' => 'application/json',
                    ],
                    [
                        'rel' => 'manifest',
                        'method' => 'GET',
                        'urlTemplate' => $baseUrl . '/pages/manifest{?url,locale}',
                        'accept' => 'application/json',
                    ],
                    [
                        'rel' => 'chunks',
                        'method' => 'GET',
                        'urlTemplate' => $baseUrl . '/pages/chunks{?url,locale}',
                        'accept' => 'application/json',
                    ],
                ],
                'cacheVariation' => $cacheVariation,
            ],
            'meta' => [
                'generatedAt' => now()->toIso8601String(),
            ],
        ];
    }
}
