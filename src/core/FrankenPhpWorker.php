<?php

declare(strict_types=1);

// Worker mode: never die()/exit() inside the request handler or after response emit
namespace Gemvc\Core;

use Gemvc\Core\Apm\AbstractApm;
use Gemvc\Http\Emitter\ClassicResponseEmitter;
use Gemvc\Http\Emitter\ResponseEmitterInterface;
use Gemvc\Http\NoCors;
use Gemvc\Http\StandardHttpRequest;
use Gemvc\Response\Contracts\ResponseInterface;

/**
 * FrankenPHP worker loop — boots once, handles many requests via frankenphp_handle_request().
 *
 * Isolation model (same product rules as OpenSwoole):
 * - New StandardHttpRequest + FrankenPhpBootstrap + ApiService per HTTP hit
 * - Auth / body / APM live on that Request graph
 * - Do not store request state in statics or custom singletons
 * - Never call die()/exit() in app or framework response paths used here
 *
 * @see docs/guides/frankenphp.md
 * @see docs/guides/openswoole.md
 */
class FrankenPhpWorker
{
    private SecurityManager $security;
    private HttpKernel $kernel;
    private ResponseEmitterInterface $emitter;

    public function __construct(
        ?SecurityManager $security = null,
        ?HttpKernel $kernel = null,
        ?ResponseEmitterInterface $emitter = null
    ) {
        $this->security = $security ?? new SecurityManager();
        $this->kernel = $kernel ?? new HttpKernel();
        $this->emitter = $emitter ?? new ClassicResponseEmitter();
    }

    /**
     * Run the worker event loop until FrankenPHP stops or MAX_REQUESTS is reached.
     *
     * @throws \RuntimeException when not running under FrankenPHP worker SAPI
     */
    public function run(): void
    {
        if (!function_exists('frankenphp_handle_request')) {
            throw new \RuntimeException(
                'frankenphp_handle_request() is not available. Run this script under FrankenPHP worker mode (see docs/guides/frankenphp.md).'
            );
        }

        $handler = function (): void {
            try {
                $this->handleOnce();
            } catch (\Throwable $e) {
                self::emitInternalError($e);
            }
        };

        $maxRequests = self::resolveMaxRequests();
        try {
            for ($nbRequests = 0; !$maxRequests || $nbRequests < $maxRequests; ++$nbRequests) {
                $keepRunning = self::handleFrankenPhpRequest($handler);

                gc_collect_cycles();

                if (!$keepRunning) {
                    break;
                }
            }
        } finally {
            // Flush any remaining batched traces before the worker process exits/restarts
            AbstractApm::forceSendAllBatches();
        }
    }

    /**
     * @param callable(): void $handler
     */
    private static function handleFrankenPhpRequest(callable $handler): bool
    {
        if (!function_exists('frankenphp_handle_request')) {
            throw new \RuntimeException(
                'frankenphp_handle_request() is not available. Run this script under FrankenPHP worker mode (see docs/guides/frankenphp.md).'
            );
        }

        /** @var callable(callable(): void): bool $frankenphpHandleRequest */
        $frankenphpHandleRequest = 'frankenphp_handle_request';
        return $frankenphpHandleRequest($handler);
    }

    /**
     * Handle a single request without the FrankenPHP loop (unit tests / diagnostics).
     */
    public function handleOnce(): void
    {
        $uri = isset($_SERVER['REQUEST_URI']) && is_string($_SERVER['REQUEST_URI'])
            ? $_SERVER['REQUEST_URI']
            : '/';

        // Defense-in-depth (Caddyfile remains primary edge deny)
        if (!$this->security->isRequestAllowed($uri)) {
            $this->security->emitForbidden();
            return;
        }

        NoCors::apache();
        $adapter = new StandardHttpRequest();
        $bootstrap = new FrankenPhpBootstrap($adapter->request, $this->kernel);
        try {
            $result = $bootstrap->processRequest();
            if ($result instanceof ResponseInterface) {
                $this->emitter->emit($result, $adapter->request);
            } else {
                ApiRequestDispatcher::flushApm($adapter->request, 200);
            }
        } catch (\Throwable $e) {
            self::emitInternalError($e);
            ApiRequestDispatcher::flushApm($adapter->request, 500);
        }
    }

    private static function resolveMaxRequests(): int
    {
        if (isset($_SERVER['MAX_REQUESTS']) && is_numeric($_SERVER['MAX_REQUESTS'])) {
            return (int) $_SERVER['MAX_REQUESTS'];
        }
        if (isset($_ENV['FRANKENPHP_MAX_REQUESTS']) && is_numeric($_ENV['FRANKENPHP_MAX_REQUESTS'])) {
            return (int) $_ENV['FRANKENPHP_MAX_REQUESTS'];
        }
        return 0;
    }

    private static function emitInternalError(\Throwable $e): void
    {
        if (!headers_sent()) {
            http_response_code(500);
            header('Content-Type: application/json');
        }
        echo json_encode([
            'response_code' => 500,
            'message' => 'Internal Server Error',
            'service_message' => $e->getMessage(),
            'data' => null,
        ], JSON_THROW_ON_ERROR);
    }
}
