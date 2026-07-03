<?php

namespace App\Http\Middleware;

use Illuminate\Auth\Middleware\Authenticate as Middleware;
use Illuminate\Http\Request;

class Authenticate extends Middleware
{
    /**
     * Get the path the user should be redirected to when they are not authenticated.
     *
     * This is an API-only project with no `login` web route, so there is
     * nowhere to redirect to; always let the exception render as JSON.
     */
    protected function redirectTo(Request $request): ?string
    {
        return null;
    }
}
