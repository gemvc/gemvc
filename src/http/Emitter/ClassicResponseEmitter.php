<?php

declare(strict_types=1);

namespace Gemvc\Http\Emitter;

use Gemvc\Core\ApiRequestDispatcher;
use Gemvc\Http\Request;
use Gemvc\Response\Contracts\ResponseInterface;

/**
 * Emits responses for classic PHP SAPIs (Apache, Nginx PHP-FPM) and FrankenPHP (classic & worker).
 *
 * Flushes APM traces after writing headers/body (and after fastcgi_finish_request() under PHP-FPM)
 * and never calls `die()`/`exit()`.
 */
final class ClassicResponseEmitter implements ResponseEmitterInterface
{
    public function emit(ResponseInterface $response, Request $request, ?object $nativeResponse = null): void
    {
        $responseCode = $response->getStatusCode();
        $request->_http_response_code = $responseCode;

        $response->show();

        // In PHP-FPM, finish the client response before APM flush so trace I/O never blocks client latency
        if (function_exists('fastcgi_finish_request')) {
            fastcgi_finish_request();
        }

        ApiRequestDispatcher::flushApm($request, $responseCode);
    }
}
