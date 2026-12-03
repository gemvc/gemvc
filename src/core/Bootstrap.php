<?php

declare(strict_types=1);

namespace Gemvc\Core;

use Gemvc\Http\Request;
use Gemvc\Core\GemvcError;
use Gemvc\Core\GEMVCErrorHandler;
use Gemvc\Http\Emitter\ClassicResponseEmitter;
use Gemvc\Http\Emitter\ResponseEmitterInterface;
use Gemvc\Helper\ProjectHelper;

if (ProjectHelper::isDevEnvironment()) {
    ini_set('display_errors', '1');
    ini_set('display_startup_errors', '1');
    error_reporting(E_ALL);
}

/**
 * Classic SAPI HTTP bootstrap (Apache, Nginx PHP-FPM, FrankenPHP classic).
 *
 * Lifecycle: boots {@see HttpKernel} (route `/api/{Service}/{method}` + APM root span)
 * → dispatches via {@see ApiRequestDispatcher::dispatch()} → emits via {@see ClassicResponseEmitter}.
 *
 * Long-lived workers use {@see SwooleBootstrap} or {@see FrankenPhpBootstrap} (no `die()`/`exit()`).
 */
class Bootstrap
{
    private Request $request;
    private HttpKernel $kernel;
    private ResponseEmitterInterface $emitter;
    private bool $is_web = false;
    /**
     * @var array<GemvcError>
     */
    private array $errors = [];

    public function __construct(
        Request $request,
        ?HttpKernel $kernel = null,
        ?ResponseEmitterInterface $emitter = null
    ) {
        $this->request = $request;
        $this->kernel = $kernel ?? new HttpKernel();
        $this->emitter = $emitter ?? new ClassicResponseEmitter();

        ProjectHelper::disableOpcacheIfDev();

        $isApi = $this->kernel->boot($this->request, RouteResolver::MODE_API_PREFIX);
        $this->is_web = !$isApi;
        $this->runApp();
    }

    private function runApp(): void
    {
        if ($this->is_web) {
            $this->handleWebRequest();
        } else {
            if (count($this->errors) === 0) {
                $this->handleApiRequest();
            }

            // Handle any errors that occurred during API request processing
            if (count($this->errors) > 0) {
                $responseCode = $this->errors[0]->http_code;
                ApiRequestDispatcher::flushApm($this->request, $responseCode);
                GEMVCErrorHandler::handleErrors($this->errors);
            }
            die;
        }
    }

    private function handleApiRequest(): void
    {
        try {
            $response = $this->kernel->dispatch($this->request);
            if ($response === null) {
                ApiRequestDispatcher::flushApm($this->request, 200);
                return;
            }

            $this->emitter->emit($response, $this->request);
            die;
        } catch (\RuntimeException $e) {
            // Handle runtime exceptions (500 Internal Server Error) - typically from Controller database operations
            $this->errors[] = new GemvcError($e->getMessage(), 500, $e->getFile(), $e->getLine());
            $this->recordExceptionInApm($e);
        } catch (\Error $e) {
            // Handle PHP 7+ Error exceptions (method not found, etc.)
            $httpCode = self::determineHttpCodeFromError($e);
            $this->errors[] = new GemvcError($e->getMessage(), $httpCode, $e->getFile(), $e->getLine());
            $this->recordExceptionInApm($e);
        } catch (\Throwable $e) {
            // Handle other exceptions (runtime errors, etc.)
            $this->errors[] = new GemvcError($e->getMessage(), 500, $e->getFile(), $e->getLine());
            $this->recordExceptionInApm($e);
        }
    }

    private function handleWebRequest(): void
    {
        header('Content-Type: text/html; charset=UTF-8');
        $statusCode = 200;
        try {
            $serviceName = $this->request->getServiceName();
            // Load the appropriate web service class
            $serviceClass = 'App\\Web\\' . $serviceName;
            
            // If class doesn't exist, try the default controller
            if (!class_exists($serviceClass)) {
                // Check if we're looking for a static page
                $staticPath = './app/web/pages/' . strtolower($serviceName) . '.php';
                if (file_exists($staticPath)) {
                    include $staticPath;
                    return;
                }
                
                // If no static page, show 404
                $statusCode = 404;
                $this->showWebNotFound();
                return;
            }
            
            // Create controller instance
            $serviceInstance = new $serviceClass($this->request);
                       
            // Check if the requested method exists
            $method = $this->request->getMethodName();
            if (!method_exists($serviceInstance, $method)) {
                // Try using the method as a parameter to the index method
                if (method_exists($serviceInstance, 'index')) {
                    // @phpstan-ignore-next-line
                    $this->request->params['action'] = $method;
                    $method = 'index';
                } else {
                    $statusCode = 404;
                    $this->showWebNotFound();
                    return;
                }
            }

            $serviceInstance->$method();
            
        } catch (\Throwable $e) {
            // Handle errors
            $statusCode = 500;
            http_response_code(500);
            $this->recordExceptionInApm($e);
        } finally {
            $codeRaw = http_response_code();
            $finalCode = is_int($codeRaw) ? $codeRaw : $statusCode;
            if (function_exists('fastcgi_finish_request')) {
                fastcgi_finish_request();
            }
            ApiRequestDispatcher::flushApm($this->request, $finalCode);
        }
        
        die;
    }

    private function showWebNotFound(): void
    {
        header('HTTP/1.0 404 Not Found');
        $custom404Path = ProjectHelper::appDir() . DIRECTORY_SEPARATOR . 'web' . DIRECTORY_SEPARATOR . 'Error' . DIRECTORY_SEPARATOR . '404.php';
        if (file_exists($custom404Path)) {
            include $custom404Path;
        } else {
            $this->show404Error();
        }
    }
    
    /**
     * Show 404 page not found error
     * 
     * @return void
     */
    private function show404Error(): void
    {
        $templatePath = $this->getTemplatePath('error-404.php');
        
        if (file_exists($templatePath)) {
            include $templatePath;
        }
    }
    
    /**
     * Get template path from startup/common/system_pages directory
     *
     * @param string $templateName Template filename (e.g., 'error-404.php')
     * @return string Full path to template file
     */
    private function getTemplatePath(string $templateName): string
    {
        return ProjectHelper::getLibrarySystemPagesPath() . DIRECTORY_SEPARATOR . $templateName;
    }

    /**
     * Record exception in APM (if available via Request object)
     * 
     * @param \Throwable $exception
     * @return void
     */
    private function recordExceptionInApm(\Throwable $exception): void
    {
        ApiRequestDispatcher::recordExceptionInApm($this->request, $exception);
    }
    
    /**
     * Determine HTTP status code from Error exception
     * 
     * @param \Error $e The error exception
     * @return int HTTP status code (404 for not found errors, 500 for others)
     */
    private static function determineHttpCodeFromError(\Error $e): int {
        $message = $e->getMessage();
        
        // Check for method/class not found errors
        if (str_contains($message, 'Call to undefined method') ||
            str_contains($message, 'Method') && str_contains($message, 'does not exist') ||
            str_contains($message, 'not found') ||
            str_contains($message, 'does not exist')) {
            return 404;
        }
        
        return 500;
    }
}