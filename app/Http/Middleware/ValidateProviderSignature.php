<?php

namespace App\Http\Middleware;

use App\Models\Organization;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * Rejects webhook requests that were not signed by the organization's own phone account. The URL's
 * provider segment must be the organization's current provider, so a Twilio URL can't reach a Telnyx org.
 */
class ValidateProviderSignature
{
    public function handle(Request $request, Closure $next): Response
    {
        $route = $request->route();
        $organization = $route->parameter('organization');

        if (! $organization instanceof Organization || ! $organization->hasTelephony()
            || $route->parameter('provider') !== $organization->telephony_provider) {
            abort(404);
        }

        if (! $organization->telephony()->validWebhook($request)) {
            abort(403, 'Invalid webhook signature.');
        }

        // Controllers get the organization; the provider segment has done its job.
        $route->forgetParameter('provider');

        return $next($request);
    }
}
