<?php

declare(strict_types=1);

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Route;
use Symfony\Component\HttpFoundation\Response;

/**
 * Makes the transfer panel describe the API it is being read through.
 *
 * TransferPanelService is shared by the browser page and the API, and it names the endpoints with the WEB routes
 * (`player.transfer.quote|store|index|panel`: cookie session, CSRF). A token client that followed `submit_url` would call a route
 * it cannot authenticate against. On the api.v1.wallet.transfers.* routes only, those four fields are replaced with the matching API
 * route URLs. Nothing else in the payload is touched, and the web page keeps getting the web URLs.
 */
final class UseApiUrlsInTransferPanel
{
    private const MAP = [
        'quote_url' => 'api.v1.wallet.transfers.quote',
        'submit_url' => 'api.v1.wallet.transfers.store',
        'history_url' => 'api.v1.wallet.transfers.index',
        'panel_url' => 'api.v1.wallet.transfers.panel',
    ];

    public function handle(Request $request, Closure $next): Response
    {
        $response = $next($request);

        if (! $response instanceof JsonResponse) {
            return $response;
        }

        $body = $response->getData(true);
        if (! is_array($body) || ! isset($body['data']) || ! is_array($body['data'])) {
            return $response;
        }

        $changed = false;
        foreach (self::MAP as $field => $routeName) {
            if (array_key_exists($field, $body['data']) && Route::has($routeName)) {
                $body['data'][$field] = route($routeName);
                $changed = true;
            }
        }

        return $changed ? $response->setData($body) : $response;
    }
}
