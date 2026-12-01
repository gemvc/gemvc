<?php
// Worker mode: never call die()/exit() — process must stay alive for frankenphp_handle_request()
namespace Gemvc\Core;

use Gemvc\Http\Request;
use Gemvc\Http\Response;
use Gemvc\Http\ResponseInterface;

/**
 * FrankenPHP worker bootstrap — return responses (no die), classic /api/{Service}/{method} routing.
 *
 * Mirrors {@see SwooleBootstrap}'s lifecycle and {@see Bootstrap}'s URL hop for `api`.
 */
class FrankenPhpBootstrap
{
    private Request $request;

    private bool $isApi = true;

    public function __construct(Request $request)
    {
        $this->request = $request;
        $this->extractRouteInfo();
        ApiRequestDispatcher::initializeApm($this->request);
    }

    /**
     * Same hop semantics as Bootstrap::setRequestedService (Apache/Nginx/FrankenPHP classic).
     */
    private function extractRouteInfo(): void
    {
        $method = 'index';
        $urlPath = $this->request->requestedUrl;
        if (($queryPos = strpos($urlPath, '?')) !== false) {
            $urlPath = substr($urlPath, 0, $queryPos);
        }
        $segments = explode('/', $urlPath);

        $isRootUrl = empty($urlPath) ||
            $urlPath === '/' ||
            (count($segments) <= 1 && empty(array_filter($segments)));

        if ($isRootUrl) {
            $this->isApi = true;
            $this->request->setServiceName('Index');
            $this->request->setMethodName('index');
            return;
        }

        $serviceIndex = is_numeric($_ENV['SERVICE_IN_URL_SECTION'] ?? 1)
            ? (int) ($_ENV['SERVICE_IN_URL_SECTION'] ?? 1)
            : 1;
        $service = isset($segments[$serviceIndex])
            ? strtolower((string) $segments[$serviceIndex])
            : '';

        if ($service === 'api') {
            $this->isApi = true;
            if (isset($segments[$serviceIndex + 1]) && $segments[$serviceIndex + 1] !== '') {
                $service = ucfirst($segments[$serviceIndex + 1]);
            } else {
                $service = 'Index';
            }
            if (isset($segments[$serviceIndex + 2]) && $segments[$serviceIndex + 2] !== '') {
                $method = $segments[$serviceIndex + 2];
            }
        } else {
            // Non-/api paths are not served by the worker API stack (use classic or OpenSwoole for web UI)
            $this->isApi = false;
            $service = $service !== '' ? ucfirst($service) : 'Index';
            if (isset($segments[$serviceIndex + 1]) && $segments[$serviceIndex + 1] !== '') {
                $method = $segments[$serviceIndex + 1];
            }
        }

        $this->request->setServiceName($service);
        $this->request->setMethodName($method);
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

        return ApiRequestDispatcher::dispatch($this->request);
    }
}
