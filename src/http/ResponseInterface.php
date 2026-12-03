<?php

declare(strict_types=1);

namespace Gemvc\Http;

/**
 * Contract for HTTP responses emitted across classic SAPIs and OpenSwoole.
 */
interface ResponseInterface
{
    /** Emit status, headers, and body to an OpenSwoole HTTP response object. */
    public function showSwoole(object $response): void;
}