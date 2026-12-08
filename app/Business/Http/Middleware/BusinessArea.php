<?php

namespace App\Business\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * The `business` middleware on every Business tools page (routes/web/business.php):
 * `business:stock` lets a request in only when the shop has that feature switched on
 * (docs/BUSINESS_TOOLS_BUILD.md). Business tools are not open to any shop yet, so for now every
 * request is a 404: part 1 adds the feature check and sets BusinessContext from CurrentShop.
 */
class BusinessArea
{
    public function handle(Request $request, Closure $next, ?string $feature = null): Response
    {
        abort(404);
    }
}
