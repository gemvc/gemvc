<?php

declare(strict_types=1);

namespace Gemvc\Core;

use Gemvc\Helper\ProjectHelper;
use Gemvc\Http\Emitter\SwooleResponseEmitter;
use Gemvc\Http\SwooleRequest;
use Gemvc\Core\SwooleBootstrap;
use Gemvc\Core\SecurityManager;
use Gemvc\Core\HotReloadManager;
use Gemvc\Response\Contracts\ResponseInterface;

/**
 * OpenSwoole HTTP Server Manager
 * 
 * Handles the main OpenSwoole server lifecycle and event management
 */
class OpenSwooleServer
{
    /** @var \OpenSwoole\HTTP\Server */
    private $server;
    private SwooleServerConfig $config;
    private SecurityManager $security;
    private HotReloadManager $hotReload;

    public function __construct()
    {
        $this->validateEnvironment();
        $this->loadDependencies();
        $this->initializeComponents();
        $this->createServer();
        $this->configureServer();
        $this->setupEventHandlers();
    }

    /**
     * Start the OpenSwoole server
     */
    public function start(): void
    {
        $this->server->start();
    }

    /**
     * Validate that OpenSwoole extension is loaded
     */
    private function validateEnvironment(): void
    {
        if (!extension_loaded('openswoole')) {
            die("OpenSwoole extension is not installed.\n");
        }
    }

    /**
     * Load Composer autoloader
     */
    private function loadDependencies(): void
    {
        // Check if autoloader is already loaded (e.g., from index.php)
        if (class_exists('Composer\Autoload\ClassLoader')) {
            // Autoloader already loaded, skip loading
            ProjectHelper::loadEnv();
            return;
        }

        $autoloaderFound = false;
        $autoloaderPaths = [
            // First priority: for when index.php is in the project root
            __DIR__ . '/../../vendor/autoload.php',
            
            // Second priority: for library development mode
            __DIR__ . '/../../../vendor/autoload.php',
        ];

        foreach ($autoloaderPaths as $path) {
            if (file_exists($path)) {
                require_once $path;
                $autoloaderFound = true;
                break;
            }
        }

        if (!$autoloaderFound) {
            die("Composer's autoloader not found. Please run 'composer install'.");
        }

        ProjectHelper::loadEnv();
    }

    /**
     * Initialize all components
     */
    private function initializeComponents(): void
    {
        $this->config = new SwooleServerConfig();
        $this->security = new SecurityManager();
        $this->hotReload = new HotReloadManager();
    }

    /**
     * Create the OpenSwoole HTTP server
     */
    private function createServer(): void
    {
        $this->server = new \OpenSwoole\HTTP\Server(
            $this->config->getHost(),
            $this->config->getPort()
        );
    }

    /**
     * Configure server settings
     */
    private function configureServer(): void
    {
        $this->server->set($this->config->getConfig());
    }

    /**
     * Setup all event handlers
     */
    private function setupEventHandlers(): void
    {
        $this->setupServerStartHandler();
        $this->setupWorkerStartHandler();
        $this->setupRequestHandler();
        $this->setupWorkerErrorHandler();
    }

    /**
     * Handle server start event
     */
    private function setupServerStartHandler(): void
    {
        $this->server->on("start", function ($server) {
            echo "OpenSwoole server started at " . $this->config->getHost() . ":" . $this->config->getPort() . "\n";
        });
    }

    /**
     * Handle worker start event
     */
    private function setupWorkerStartHandler(): void
    {
        $this->server->on("workerStart", function ($server, $workerId) {
            if ($this->config->isDev()) {
                ProjectHelper::disableOpcacheIfDev();
            }
            if ($workerId === 0 && $this->config->isDev()) {
                $this->hotReload->startHotReload($server);
            }
            echo "Worker #$workerId started\n";
        });
    }

    /**
     * Handle HTTP request event
     */
    private function setupRequestHandler(): void
    {
        $emitter = new \Gemvc\Http\Emitter\SwooleResponseEmitter();
        $kernel = new HttpKernel();

        $this->server->on("request", function ($request, $response) use ($emitter, $kernel) {
            self::processIncomingRequest($request, $response, $this->security, $kernel, $emitter);
        });
    }

    /**
     * Handle one OpenSwoole HTTP request.
     *
     * A parse failure already stored on the GEMVC request is emitted and not dispatched.
     * The kernel is stateless, so a rejected request does not affect the next one.
     */
    public static function processIncomingRequest(
        object $incoming,
        object $nativeResponse,
        SecurityManager $security,
        HttpKernel $kernel,
        SwooleResponseEmitter $emitter
    ): void {
        $sr = null;
        try {
            $requestUri = '';
            if (isset($incoming->server) && is_array($incoming->server)) {
                $uri = $incoming->server['request_uri'] ?? '';
                $requestUri = is_string($uri) ? $uri : '';
            }
            if (!$security->isRequestAllowed($requestUri)) {
                $security->sendSecurityResponse($nativeResponse);
                return;
            }

            $sr = new SwooleRequest($incoming);
            $prepared = $sr->request->response;
            if ($prepared instanceof ResponseInterface) {
                $emitter->emit($prepared, $sr->request, $nativeResponse);
                return;
            }

            $bs = new SwooleBootstrap($sr->request, $kernel);
            $result = $bs->processRequest();

            if ($result instanceof ResponseInterface) {
                $emitter->emit($result, $sr->request, $nativeResponse);
            } else {
                ApiRequestDispatcher::flushApm($sr->request, 200);
            }
        } catch (\Throwable $e) {
            self::emitRequestError($e, $nativeResponse);
            if ($sr !== null) {
                ApiRequestDispatcher::flushApm($sr->request, 500);
            }
        }
    }

    /**
     * Handle worker error event
     */
    private function setupWorkerErrorHandler(): void
    {
        $this->server->on("workerError", function ($server, $workerId, $workerPid, $exitCode, $signal) {
            error_log("Worker #$workerId crashed. Exit code: $exitCode, Signal: $signal");
        });
    }

    /**
     * Handle request processing errors
     */
    private static function emitRequestError(\Throwable $e, object $response): void
    {
        error_log("Error processing request: " . $e->getMessage());
        \Gemvc\Http\Response::internalError($e->getMessage())->showSwoole($response);
    }
}
