<?php

namespace App\Http\Middleware;

use App\Models\Organization;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * Only members of the organization in the URL may use its API routes.
 */
class EnsureOrganizationMember
{
    public function handle(Request $request, Closure $next): Response
    {
        $organization = $request->route('organization');

        abort_unless($organization instanceof Organization && $request->user()?->canAccessTenant($organization), 404);

        return $next($request);
    }
}
