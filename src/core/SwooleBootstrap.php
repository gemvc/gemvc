<?php
//because die() is not available in Swoole
namespace Gemvc\Core;

use Gemvc\Http\Request;
use Gemvc\Http\ResponseInterface;
use Gemvc\Helper\ProjectHelper;

/**
 * SwooleBootstrap - A Bootstrap alternative for OpenSwoole environment
 * 
 * This class replaces the default Gemvc\Core\Bootstrap to work with Swoole's
 * persistent process model by returning responses instead of using die()
 */
class SwooleBootstrap
{
    private Request $request;

    /**
     * Constructor
     * 
     * @param Request $request The HTTP request object
     */
    public function __construct(Request $request)
    {
        $this->request = $request;
        
        $this->extractRouteInfo();
        ApiRequestDispatcher::initializeApm($this->request);
    }

    /**
     * Extract service and method from the URL
     */
    private function extractRouteInfo(): void
    {
        $method = "index";
        // Strip query string from URL before parsing segments
        $urlPath = $this->request->requestedUrl;
        if (($queryPos = strpos($urlPath, '?')) !== false) {
            $urlPath = substr($urlPath, 0, $queryPos);
        }
        $segments = explode('/', $urlPath);

        // Check if this is a root URL (/) in development mode
        $isRootUrl = empty($urlPath) ||
            $urlPath === '/' ||
            (count($segments) <= 2 && empty(array_filter($segments)));

        if ($isRootUrl) {
            // Route root URL to Developer/app only when optional gemvc/dev-ui is installed in dev mode
            try {
                ProjectHelper::loadEnv();
                if (
                    ProjectHelper::isDevEnvironment()
                    && class_exists(\Gemvc\Core\Developer\DeveloperController::class)
                    && file_exists(ProjectHelper::appDir() . DIRECTORY_SEPARATOR . 'api' . DIRECTORY_SEPARATOR . 'Developer.php')
                ) {
                    $this->request->setServiceName("Developer");
                    $this->request->setMethodName("app");
                    return;
                }
            } catch (\Exception $e) {
                // If env can't be loaded, continue with normal routing
            }
        }

        $serviceIndex = is_numeric($_ENV["SERVICE_IN_URL_SECTION"] ?? 1) ? (int) ($_ENV["SERVICE_IN_URL_SECTION"] ?? 1) : 1;
        $methodIndex = is_numeric($_ENV["METHOD_IN_URL_SECTION"] ?? 2) ? (int) ($_ENV["METHOD_IN_URL_SECTION"] ?? 2) : 2;

        $service = isset($segments[$serviceIndex]) && $segments[$serviceIndex] ? ucfirst($segments[$serviceIndex]) : "Index";

        if (isset($segments[$methodIndex]) && $segments[$methodIndex]) {
            $method = $segments[$methodIndex];
        }

        // Set service and method name on Request object for framework-wide access
        // This allows ApiService, APM providers, and other components to access routing metadata
        $this->request->setServiceName($service);
        $this->request->setMethodName($method);
    }

    /**
     * Process the request and return a response
     * 
     * @return ResponseInterface|null The API response
     */
    public function processRequest(): ?ResponseInterface
    {
        return ApiRequestDispatcher::dispatch($this->request);
    }
}