<?php

namespace App\Http\Middleware;

use App\Services\VisitorStats;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * Counts a storefront page seen, for Admin → Analytics → Visitors (VisitorStats decides what counts).
 * After the response is sent, so the visitor never waits for it.
 */
class RecordVisit
{
    public function handle(Request $request, Closure $next): Response
    {
        // Where this browser came from is kept in its session, so an order placed later (after signing
        // in, which changes the session's id) still knows it
        VisitorStats::rememberSource($request);

        return $next($request);
    }

    public function terminate(Request $request, Response $response): void
    {
        VisitorStats::record($request, $response);
    }
}
