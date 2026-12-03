<?php

declare(strict_types=1);

namespace Gemvc\Core;

use Gemvc\Core\Apm\ApmFactory;
use Gemvc\Core\Apm\ApmInterface;
use Gemvc\Helper\ProjectHelper;
use Gemvc\Http\HtmlResponse;
use Gemvc\Http\JsonResponse;
use Gemvc\Http\Request;
use Gemvc\Http\Response;
use Gemvc\Http\ResponseInterface;

/**
 * Shared API request dispatch, APM lifecycle, and framework exception mapping.
 *
 * Centralizes duplicated logic across {@see Bootstrap}, {@see FrankenPhpBootstrap},
 * and {@see SwooleBootstrap} without altering their public APIs or runtime semantics.
 *
 * @internal
 */
final class ApiRequestDispatcher
{
    /**
     * Initialize APM for the current request and attach it to {@see Request::$apm}.
     */
    public static function initializeApm(Request $request): ?ApmInterface
    {
        if (ApmFactory::isEnabled() === null) {
            return null;
        }

        $apm = ApmFactory::create($request);
        if ($apm !== null) {
            $request->setApm($apm);
        }

        return $apm;
    }

    /**
     * Record an exception on the request's APM root span (initializing APM lazily if needed).
     */
    public static function recordExceptionInApm(Request $request, \Throwable $exception): void
    {
        $apm = $request->apm ?? self::initializeApm($request);
        if ($apm !== null) {
            $apm->recordException([], $exception);
        }
    }

    /**
     * Extract HTTP status code from a framework response (defaults to 200).
     */
    public static function resolveResponseCode(ResponseInterface $response): int
    {
        if ($response instanceof JsonResponse || $response instanceof HtmlResponse) {
            return $response->response_code ?? 200;
        }

        return 200;
    }

    /**
     * Flush APM traces for the request after recording its HTTP status code.
     */
    public static function flushApm(Request $request, int $responseCode): void
    {
        $request->_http_response_code = $responseCode;

        if ($request->apm !== null && $request->apm->isEnabled()) {
            try {
                $request->apm->flush();
            } catch (\Throwable $e) {
                // Silently fail - don't let APM break the application
                error_log("APM: Error during flush: " . $e->getMessage());
            }
        }
    }

    /**
     * Dispatch an API request (no `die()`/`exit()`) and return a response.
     *
     * Shared across {@see Bootstrap}, {@see FrankenPhpBootstrap}, and {@see SwooleBootstrap}.
     *
     * @throws \Throwable Re-throws unexpected exceptions from the target method after APM recording
     */
    public static function dispatch(Request $request): ?ResponseInterface
    {
        $serviceName = $request->getServiceName();
        $apiServicePath = ProjectHelper::appDir() . DIRECTORY_SEPARATOR . 'api' . DIRECTORY_SEPARATOR . $serviceName . '.php';
        if (!file_exists($apiServicePath)) {
            return Response::notFound("The service path for '$serviceName' does not exist, check your service name if properly typed");
        }

        try {
            RateLimiter::enforceFromEnv($request);
        } catch (RateLimitException $e) {
            self::recordExceptionInApm($request, $e);
            return Response::tooManyRequests($e->getMessage());
        }

        try {
            $service = 'App\\Api\\' . $serviceName;
            if (!class_exists($service)) {
                return Response::notFound("The API service class '$service' does not exist");
            }
            $serviceInstance = new $service($request);
        } catch (AuthException|InternalServiceException|RateLimitException|ValidationException $e) {
            self::recordExceptionInApm($request, $e);
            return self::exceptionToResponse($e);
        } catch (\Throwable $e) {
            return Response::notFound($e->getMessage());
        }

        if (!($serviceInstance instanceof ApiService)) {
            return Response::internalError("The API service '$serviceName' must extend ApiService");
        }

        $methodName = $request->getMethodName();
        if (!method_exists($serviceInstance, $methodName)) {
            return Response::notFound("Requested method '$methodName' does not exist in service, check if you typed it correctly");
        }

        try {
            /** @var ResponseInterface|null $result */
            $result = $serviceInstance->$methodName();
            if ($serviceInstance->hasErrors()) {
                $serviceErrors = $serviceInstance->getErrors();
                $first = $serviceErrors[0];
                $json = new JsonResponse();
                return $json->create($first->http_code > 0 ? $first->http_code : 400, null, null, $first->message);
            }
            return $result;
        } catch (AuthException|InternalServiceException|RateLimitException|ValidationException $e) {
            self::recordExceptionInApm($request, $e);
            return self::exceptionToResponse($e);
        } catch (\Throwable $e) {
            self::recordExceptionInApm($request, $e);
            throw $e;
        }
    }

    /**
     * Convert a framework boundary exception into its canonical {@see JsonResponse}.
     */
    public static function exceptionToResponse(
        AuthException|InternalServiceException|RateLimitException|ValidationException $e
    ): JsonResponse {
        if ($e instanceof AuthException) {
            return $e->getCode() === 403
                ? Response::forbidden($e->getMessage())
                : Response::unauthorized($e->getMessage());
        }

        if ($e instanceof InternalServiceException) {
            return $e->getCode() === 500
                ? Response::internalError($e->getMessage())
                : Response::unauthorized($e->getMessage());
        }

        if ($e instanceof RateLimitException) {
            return Response::tooManyRequests($e->getMessage());
        }

        return Response::badRequest($e->getMessage());
    }
}
