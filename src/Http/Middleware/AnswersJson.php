<?php

namespace ClarionApp\PlaidIntegration\Http\Middleware;

use Closure;
use Illuminate\Http\Request;

/**
 * Marks a request as wanting JSON before authentication runs. An image
 * request (`Accept: image/*`) that fails sign-in would otherwise be
 * redirected to a login route; this makes it a plain 401 JSON answer
 * (contracts/api.md §New, research R10).
 */
class AnswersJson
{
    public function handle(Request $request, Closure $next)
    {
        $request->headers->set('Accept', 'application/json');

        return $next($request);
    }
}
