<?php

declare(strict_types=1);

// because die() is not available in Swoole
namespace Gemvc\Core;

use Gemvc\Http\Request;
use Gemvc\Response\Contracts\ResponseInterface;

/**
 * SwooleBootstrap - A Bootstrap alternative for OpenSwoole environment.
 *
 * Thin wrapper around {@see HttpKernel} with {@see RouteResolver::MODE_DIRECT}.
 */
class SwooleBootstrap
{
    private Request $request;
    private HttpKernel $kernel;

    /**
     * @param Request $request The HTTP request object
     */
    public function __construct(Request $request, ?HttpKernel $kernel = null)
    {
        $this->request = $request;
        $this->kernel = $kernel ?? new HttpKernel();
        $this->kernel->boot($this->request, RouteResolver::MODE_DIRECT);
    }

    /**
     * Process the request and return a response.
     *
     * @return ResponseInterface|null The API response
     */
    public function processRequest(): ?ResponseInterface
    {
        return $this->kernel->dispatch($this->request);
    }
}