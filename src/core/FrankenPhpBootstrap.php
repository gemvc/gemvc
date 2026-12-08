<?php

declare(strict_types=1);

// Worker mode: never call die()/exit() — process must stay alive for frankenphp_handle_request()
namespace Gemvc\Core;

use Gemvc\Http\Request;
use Gemvc\Http\Response;
use Gemvc\Response\Contracts\ResponseInterface;

/**
 * FrankenPHP worker bootstrap — return responses (no die), classic /api/{Service}/{method} routing.
 *
 * Thin wrapper around {@see HttpKernel} with {@see RouteResolver::MODE_API_PREFIX}.
 */
class FrankenPhpBootstrap
{
    private Request $request;
    private HttpKernel $kernel;
    private bool $isApi = true;

    public function __construct(Request $request, ?HttpKernel $kernel = null)
    {
        $this->request = $request;
        $this->kernel = $kernel ?? new HttpKernel();
        $this->isApi = $this->kernel->boot($this->request, RouteResolver::MODE_API_PREFIX);
    }

    /**
     * @return ResponseInterface|null
     */
    public function processRequest(): ?ResponseInterface
    {
        if (!$this->isApi) {
            return Response::notFound(
                'FrankenPHP worker serves /api/{Service}/{method} only. Non-API paths are not handled in worker mode.'
            );
        }

        return $this->kernel->dispatch($this->request);
    }
}
