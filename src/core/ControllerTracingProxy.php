<?php

declare(strict_types=1);

namespace Gemvc\Core;

use Gemvc\Core\Apm\AbstractApm;
use Gemvc\Core\Apm\ApmInterface;
use Gemvc\Http\JsonResponse;
use Gemvc\Response\Contracts\ResponseInterface;

/**
 * Proxy class for Controller that intercepts method calls and creates APM spans.
 *
 * This class allows fluent syntax: `$apiService->callController($controller)->method()`.
 *
 * This is a magic method proxy - all controller methods are intercepted via `__call()`.
 * Static analysis tools may warn about undefined methods, but this is expected behavior.
 *
 * @internal Used by ApiServiceSharedTrait::callController()
 * @method JsonResponse create() Intercepts create() method calls
 * @method JsonResponse read() Intercepts read() method calls
 * @method JsonResponse update() Intercepts update() method calls
 * @method JsonResponse delete() Intercepts delete() method calls
 * @method JsonResponse list() Intercepts list() method calls
 * @method ResponseInterface __call(string $methodName, array<mixed> $args) Intercepts any controller method call
 */
class ControllerTracingProxy
{
    private Controller $controller;
    private ?ApmInterface $apm;

    public function __construct(Controller $controller, ?ApmInterface $apm)
    {
        $this->controller = $controller;
        $this->apm = $apm;
    }

    /**
     * Intercept method calls and create APM spans.
     *
     * Tracing is controlled by APM_TRACE_CONTROLLER environment variable.
     *
     * @param string $methodName The method name being called
     * @param array<mixed> $args The arguments passed to the method
     * @return ResponseInterface The response returned by the controller method
     */
    public function __call(string $methodName, array $args): ResponseInterface
    {
        if (!self::shouldTraceController() || $this->apm === null) {
            /** @var callable $callable */
            $callable = [$this->controller, $methodName];
            /** @var ResponseInterface $result */
            $result = call_user_func_array($callable, $args);
            return $result;
        }

        $controllerName = get_class($this->controller);
        $parts = explode('\\', $controllerName);
        $controllerName = $parts[count($parts) - 1] ?? 'Unknown';

        $controllerSpan = $this->apm->startSpan('controller-operation', [
            'controller.name' => $controllerName,
            'controller.method' => $methodName,
        ], ApmInterface::SPAN_KIND_INTERNAL);

        try {
            /** @var callable $callable */
            $callable = [$this->controller, $methodName];
            /** @var ResponseInterface $result */
            $result = call_user_func_array($callable, $args);

            $statusCode = $result->getStatusCode();
            $status = ($statusCode >= 400) ? ApmInterface::STATUS_ERROR : ApmInterface::STATUS_OK;

            $spanAttributes = [
                'controller.result' => 'success',
                'http.status_code' => $statusCode,
                'http.response.content_type' => $result->getContentType(),
            ];

            if ($this->apm->shouldTraceResponse() && $result instanceof JsonResponse) {
                $responseData = $result->json_response ?? '';
                if ($responseData === false || empty($responseData)) {
                    $responseData = json_encode($result, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
                }

                if (is_string($responseData)) {
                    $responseData = AbstractApm::limitStringForTracing($responseData);
                }

                $spanAttributes['response.message'] = $result->message ?? '';
                $spanAttributes['response.service_message'] = $result->service_message ?? '';
                $spanAttributes['response.data'] = $responseData;
                $spanAttributes['response.count'] = $result->count !== null ? (string) $result->count : 'null';
            }

            $this->apm->endSpan($controllerSpan, $spanAttributes, $status);

            return $result;
        } catch (\Throwable $e) {
            if (!empty($controllerSpan)) {
                $this->apm->recordException($controllerSpan, $e);
                $this->apm->endSpan($controllerSpan, [
                    'controller.result' => 'error',
                    'error.message' => $e->getMessage(),
                ], ApmInterface::STATUS_ERROR);
            }

            throw $e;
        }
    }

    /**
     * @return bool True if APM_TRACE_CONTROLLER is set to '1' or 'true'
     */
    private static function shouldTraceController(): bool
    {
        $value = $_ENV['APM_TRACE_CONTROLLER'] ?? null;
        return ($value === '1' || $value === 'true');
    }
}
