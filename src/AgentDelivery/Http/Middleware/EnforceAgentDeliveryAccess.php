<?php

declare(strict_types=1);

namespace Capell\AgentDelivery\Http\Middleware;

use Capell\AgentDelivery\Contracts\AgentDeliveryAccessPolicyContributor;
use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;
use Symfony\Component\HttpFoundation\Response;

final class EnforceAgentDeliveryAccess
{
    public function handle(Request $request, Closure $next): Response
    {
        $mode = config('capell-agent-delivery.access_mode', 'public');

        abort_unless(in_array($mode, ['public', 'authenticated'], true), 503);

        if ($mode === 'authenticated') {
            $this->authorizeAuthenticated($request);
        }

        foreach (app()->tagged(AgentDeliveryAccessPolicyContributor::TAG) as $contributor) {
            abort_unless($contributor instanceof AgentDeliveryAccessPolicyContributor && $contributor->allows($request), 403);
        }

        return $next($request);
    }

    /**
     * Authenticated mode names the guard that identifies the caller and the ability the
     * caller must hold. With no ability configured every request is refused, so a signed-in
     * account that has nothing to do with delivery (a customer) never reads pages by default.
     */
    private function authorizeAuthenticated(Request $request): void
    {
        $guard = config('capell-agent-delivery.access_guard');
        $ability = config('capell-agent-delivery.access_ability');

        abort_unless(is_string($ability) && $ability !== '', 503);

        $user = $request->user(is_string($guard) && $guard !== '' ? $guard : null);

        abort_if($user === null, 401);
        abort_unless(Gate::forUser($user)->allows($ability), 403);
    }
}
