<?php

declare(strict_types=1);

namespace Gemvc\Http\Emitter;

use Gemvc\Http\Request;
use Gemvc\Response\Contracts\ResponseInterface;

/**
 * Contract for emitting a {@see ResponseInterface} and flushing request APM traces
 * on a specific server runtime (Apache/Nginx/FrankenPHP vs OpenSwoole).
 */
interface ResponseEmitterInterface
{
    /**
     * Emit the response and flush APM traces for `$request`.
     *
     * Must never call `die()`/`exit()` so the same emitter works in both classic and worker loops.
     *
     * @param ResponseInterface $response Framework or ecosystem response to emit
     * @param Request $request Associated request (for APM status code & trace flush)
     * @param object|null $nativeResponse Runtime-specific native response object (e.g. OpenSwoole\HTTP\Response)
     */
    public function emit(ResponseInterface $response, Request $request, ?object $nativeResponse = null): void;
}
