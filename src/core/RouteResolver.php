<?php

declare(strict_types=1);

namespace Gemvc\Core;

use Gemvc\Helper\ProjectHelper;
use Gemvc\Http\Request;

/**
 * Unified URL route resolver shared across classic SAPIs, FrankenPHP workers, and OpenSwoole.
 *
 * Extracts service and method names from {@see Request::$requestedUrl} and writes them onto
 * the Request object via {@see Request::setServiceName()} and {@see Request::setMethodName()}.
 */
final class RouteResolver
{
    /** Classic / FrankenPHP routing: `/api/{Service}/{method}` (with `api` hop). */
    public const MODE_API_PREFIX = 'api_prefix';

    /** OpenSwoole routing: `SERVICE_IN_URL_SECTION` / `METHOD_IN_URL_SECTION` (no automatic `api` hop). */
    public const MODE_DIRECT = 'direct';

    /**
     * Resolve service and method names onto `$request`.
     *
     * @param Request $request
     * @param self::MODE_API_PREFIX|self::MODE_DIRECT|string $mode
     * @return bool True when the resolved route targets the API layer, false for non-API/web paths
     */
    public static function resolve(Request $request, string $mode = self::MODE_API_PREFIX): bool
    {
        $urlPath = self::stripQueryString($request->requestedUrl);
        $segments = explode('/', $urlPath);

        if ($mode === self::MODE_DIRECT) {
            return self::resolveDirect($request, $urlPath, $segments);
        }

        return self::resolveApiPrefix($request, $urlPath, $segments);
    }

    /**
     * @param list<string> $segments
     */
    private static function resolveApiPrefix(Request $request, string $urlPath, array $segments): bool
    {
        $method = 'index';
        $isRootUrl = $urlPath === ''
            || $urlPath === '/'
            || (count($segments) <= 1 && empty(array_filter($segments)));

        if ($isRootUrl) {
            $request->setServiceName('Index');
            $request->setMethodName('index');
            return true;
        }

        $serviceIndex = self::envSegmentIndex('SERVICE_IN_URL_SECTION', 1);
        $rawService = isset($segments[$serviceIndex]) ? strtolower($segments[$serviceIndex]) : '';

        if ($rawService === 'api') {
            $service = (isset($segments[$serviceIndex + 1]) && $segments[$serviceIndex + 1] !== '')
                ? ucfirst($segments[$serviceIndex + 1])
                : 'Index';

            if (isset($segments[$serviceIndex + 2]) && $segments[$serviceIndex + 2] !== '') {
                $method = $segments[$serviceIndex + 2];
            }

            $request->setServiceName($service);
            $request->setMethodName($method);
            return true;
        }

        $service = $rawService !== '' ? ucfirst($rawService) : 'Home';
        if (isset($segments[$serviceIndex + 1]) && $segments[$serviceIndex + 1] !== '') {
            $method = $segments[$serviceIndex + 1];
        }

        $request->setServiceName($service);
        $request->setMethodName($method);
        return false;
    }

    /**
     * @param list<string> $segments
     */
    private static function resolveDirect(Request $request, string $urlPath, array $segments): bool
    {
        $method = 'index';
        $isRootUrl = $urlPath === ''
            || $urlPath === '/'
            || (count($segments) <= 2 && empty(array_filter($segments)));

        if ($isRootUrl) {
            try {
                ProjectHelper::loadEnv();
                if (
                    ProjectHelper::isDevEnvironment()
                    && class_exists(\Gemvc\Core\Developer\DeveloperController::class)
                    && file_exists(ProjectHelper::appDir() . DIRECTORY_SEPARATOR . 'api' . DIRECTORY_SEPARATOR . 'Developer.php')
                ) {
                    $request->setServiceName('Developer');
                    $request->setMethodName('app');
                    return true;
                }
            } catch (\Throwable) {
                // If env cannot be loaded, continue with standard direct routing
            }
        }

        $serviceIndex = self::envSegmentIndex('SERVICE_IN_URL_SECTION', 1);
        $methodIndex = self::envSegmentIndex('METHOD_IN_URL_SECTION', 2);

        $service = (isset($segments[$serviceIndex]) && $segments[$serviceIndex] !== '')
            ? ucfirst($segments[$serviceIndex])
            : 'Index';

        if (isset($segments[$methodIndex]) && $segments[$methodIndex] !== '') {
            $method = $segments[$methodIndex];
        }

        $request->setServiceName($service);
        $request->setMethodName($method);
        return true;
    }

    private static function stripQueryString(string $url): string
    {
        $queryPos = strpos($url, '?');
        return $queryPos !== false ? substr($url, 0, $queryPos) : $url;
    }

    private static function envSegmentIndex(string $envKey, int $default): int
    {
        $raw = $_ENV[$envKey] ?? $default;
        return is_numeric($raw) ? (int) $raw : $default;
    }
}
