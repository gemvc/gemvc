<?php

declare(strict_types=1);

namespace Gemvc\Core;

use Gemvc\Http\Request;
use Gemvc\Http\Response;
use Gemvc\Response\Contracts\ResponseInterface;

/**
 * Unified, `die()`-free HTTP kernel shared across classic SAPIs, FrankenPHP workers, and OpenSwoole.
 *
 * Orchestrates route resolution ({@see RouteResolver}), APM initialization, and API dispatch
 * ({@see ApiRequestDispatcher}) without coupling to any specific server emission mechanism.
 */
final class HttpKernel
{
    /**
     * Resolve the route onto `$request` and initialize APM tracing.
     *
     * @param Request $request
     * @param RouteResolver::MODE_API_PREFIX|RouteResolver::MODE_DIRECT|string $routingMode
     * @return bool True if the resolved route targets the API layer, false for non-API/web paths
     */
    public function boot(Request $request, string $routingMode = RouteResolver::MODE_API_PREFIX): bool
    {
        $isApi = RouteResolver::resolve($request, $routingMode);
        ApiRequestDispatcher::initializeApm($request);
        return $isApi;
    }

    /**
     * Dispatch an already-booted API {@see Request} and return its response.
     *
     * @throws \Throwable Re-throws unexpected exceptions from the target method after APM recording
     */
    public function dispatch(Request $request): ?ResponseInterface
    {
        return ApiRequestDispatcher::dispatch($request);
    }

    /**
     * Full request lifecycle: boot (route + APM) and dispatch without calling `die()`/`exit()`.
     *
     * @param Request $request
     * @param RouteResolver::MODE_API_PREFIX|RouteResolver::MODE_DIRECT|string $routingMode
     * @param bool $apiOnly When true, non-API paths return a 404 JsonResponse
     * @throws \Throwable Re-throws unexpected exceptions from the target method after APM recording
     */
    public function handle(
        Request $request,
        string $routingMode = RouteResolver::MODE_API_PREFIX,
        bool $apiOnly = true
    ): ?ResponseInterface {
        $isApi = $this->boot($request, $routingMode);
        if ($apiOnly && !$isApi) {
            return Response::notFound('Non-API paths are not handled by this API kernel.');
        }

        return $this->dispatch($request);
    }
}
