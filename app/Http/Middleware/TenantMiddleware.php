<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * Resolves the tenant for the current request from the authenticated user
 * and makes it available for the remainder of the request lifecycle.
 *
 * Must run after the `auth:api` middleware so that auth()->user() is resolved.
 */
class TenantMiddleware
{
    public function handle(Request $request, Closure $next): Response
    {
        $user = auth()->user();

        if (!$user) {
            return response()->json([
                'success' => false,
                'message' => 'Unauthenticated.',
            ], 401);
        }

        if (empty($user->tenant_id)) {
            return response()->json([
                'success' => false,
                'message' => 'No tenant is associated with this account.',
            ], 403);
        }

        $tenantId = $user->tenant_id;

        // Bind into the container so it can be resolved anywhere (services,
        // repositories, model global scopes) via app('tenant_id') without
        // needing access to the Request instance.
        app()->instance('tenant_id', $tenantId);

        // Also attach to the request attributes so it travels naturally
        // through anything that already has access to the Request object.
        $request->attributes->set('tenant_id', $tenantId);

        return $next($request);
    }
}
