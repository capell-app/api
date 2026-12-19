<?php

declare(strict_types=1);

use Capell\AgentDelivery\Tests\AgentDeliveryTestCase;
use Capell\Api\Tests\ApiTestCase;

pest()->extend(ApiTestCase::class)->group('api')->in('Feature', 'Fixtures', 'Integration');
pest()->extend(AgentDeliveryTestCase::class)->group('api', 'agent-delivery')->in('AgentDelivery');
