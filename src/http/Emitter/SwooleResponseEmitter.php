<?php

declare(strict_types=1);

namespace Gemvc\Http\Emitter;

use Gemvc\Core\ApiRequestDispatcher;
use Gemvc\Http\Request;
use Gemvc\Http\ResponseInterface;

/**
 * Emits responses for OpenSwoole HTTP servers and flushes APM traces after sending.
 */
final class SwooleResponseEmitter implements ResponseEmitterInterface
{
    public function emit(ResponseInterface $response, Request $request, ?object $nativeResponse = null): void
    {
        if ($nativeResponse === null) {
            throw new \InvalidArgumentException('SwooleResponseEmitter::emit() requires the native OpenSwoole response object.');
        }

        $responseCode = ApiRequestDispatcher::resolveResponseCode($response);
        $response->showSwoole($nativeResponse);
        ApiRequestDispatcher::flushApm($request, $responseCode);
    }
}
