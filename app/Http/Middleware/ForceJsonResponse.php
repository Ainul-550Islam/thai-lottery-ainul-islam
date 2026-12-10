<?php

declare(strict_types=1);

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * Makes a route answer JSON no matter what the client sent in `Accept`.
 *
 * WHY IT EXISTS
 * BalanceTransferController::index() is content-negotiated: a browser (`Accept: text/html`) gets the transfers
 * page, anything that "expects JSON" gets the API envelope. The wallet transfer API (`api.v1.wallet.transfers.*`)
 * is JSON-only, but an API client that forgets the header (curl, a script, a mobile SDK) would otherwise be handed
 * HTML. This middleware pins the negotiation for those routes only; it touches nothing else.
 *
 * Symfony caches the parsed Accept header the first time anything asks for it, so setting the header alone is not
 * enough once an earlier middleware has looked at it. The cache is cleared here too.
 */
final class ForceJsonResponse
{
    public function handle(Request $request, Closure $next): Response
    {
        $request->headers->set('Accept', 'application/json');

        // protected ?array $acceptableContentTypes — reset so expectsJson() / wantsJson() see the header set above
        (function (): void {
            $this->acceptableContentTypes = null;
        })->call($request);

        return $next($request);
    }
}
