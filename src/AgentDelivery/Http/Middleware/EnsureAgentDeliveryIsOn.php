<?php

declare(strict_types=1);

namespace Capell\AgentDelivery\Http\Middleware;

use Capell\AgentDelivery\Support\AgentDeliverySwitch;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;

/** Runs before sign-in and rate limiting, and answers as an unknown address would, so a site that has the addresses off gives no hint they exist. */
final class EnsureAgentDeliveryIsOn
{
    public function handle(Request $request, Closure $next): Response
    {
        if (! AgentDeliverySwitch::isOn()) {
            // The same answer as an address that does not exist, so a probe cannot tell the two apart.
            throw new NotFoundHttpException(sprintf('The route %s could not be found.', $request->path()));
        }

        return $next($request);
    }
}
