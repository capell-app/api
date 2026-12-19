<?php

declare(strict_types=1);

namespace Capell\AgentDelivery\Contracts;

use Illuminate\Http\Request;

interface AgentDeliveryAccessPolicyContributor
{
    public const string TAG = 'capell.agent_delivery.access_policy_contributors';

    public function allows(Request $request): bool;
}
