<?php

namespace ClarionApp\PlaidIntegration\Http\Middleware;

use Closure;
use Illuminate\Http\Request;

/**
 * Shape-only stub (spec 141 T069 implements it): passes the request through.
 */
class AnswersJson
{
    public function handle(Request $request, Closure $next)
    {
        return $next($request);
    }
}
