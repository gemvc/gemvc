<?php

declare(strict_types=1);
namespace Gemvc\Http;

use Gemvc\Core\WebserverDetector;
use Gemvc\Http\Client\AsyncHttpClient;
use Gemvc\Http\Client\SwooleHttpClient;

/**
 * Asynchronous / concurrent outbound HTTP client wrapper (PHP 8.2+).
 *
 * Wraps `gemvc/http-client` ({@see AsyncHttpClient} via `curl_multi`, or {@see SwooleHttpClient}
 * coroutines under OpenSwoole). Supports batched concurrent calls via {@see executeAll()} and
 * non-blocking {@see fireAndForget()}. For sibling microservice calls with discovery and HMAC trust,
 * prefer {@see ServiceCall}.
 *
 * @package Gemvc\Http
 *
 * @example
 * $async = (new AsyncApiCall())->setMaxConcurrency(5)->setTimeouts(10, 30);
 * $async->addGet('users', 'https://api.example.com/users', ['page' => 1])
 *       ->addPost('create', 'https://api.example.com/create', ['name' => 'Test']);
 * $results = $async->executeAll();
 */
class AsyncApiCall
{
    /**
     * Internal HTTP client instance (lazy-loaded with environment detection)
     * 
     * @var AsyncHttpClient|SwooleHttpClient|null
     */
    private AsyncHttpClient|SwooleHttpClient|null $internalClient = null;

    /**
     * Maximum concurrent requests (0 = unlimited)
     */
    private int $maxConcurrency = 10;

    /**
     * Connection timeout in seconds
     */
    private int $connect_timeout = 30;

    /**
     * Total request timeout in seconds
     */
    private int $timeout = 60;

    /**
     * SSL client certificate path
     */
    private ?string $ssl_cert = null;

    /**
     * SSL client private key path
     */
    private ?string $ssl_key = null;

    /**
     * CA certificate path
     */
    private ?string $ssl_ca = null;

    /**
     * Verify peer flag
     */
    private bool $ssl_verify_peer = true;

    /**
     * Verify host setting: 0, 1, or 2
     */
    private int $ssl_verify_host = 2;

    // Note: Retry functionality reserved for future implementation
    // Currently, retries are not implemented in async execution
    // but properties are kept for API compatibility

    /**
     * Default user agent
     */
    private string $userAgent = 'gemserver-async';

    /**
     * Constructor
     */
    public function __construct()
    {
        // Initialize default configuration
    }

    // ---------------- Configuration Methods (Fluent API) ----------------

    /**
     * Set maximum concurrent requests
     */
    public function setMaxConcurrency(int $maxConcurrency): self
    {
        $this->maxConcurrency = max(1, $maxConcurrency);
        return $this;
    }

    /**
     * Configure connection and total timeouts (seconds)
     */
    public function setTimeouts(int $connectTimeout, int $timeout): self
    {
        $this->connect_timeout = max(1, $connectTimeout);
        $this->timeout = max(1, $timeout);
        return $this;
    }

    /**
     * Configure SSL client options
     */
    public function setSsl(?string $certPath, ?string $keyPath, ?string $caPath = null, bool $verifyPeer = true, int $verifyHost = 2): self
    {
        $this->ssl_cert = $certPath;
        $this->ssl_key = $keyPath;
        $this->ssl_ca = $caPath;
        $this->ssl_verify_peer = $verifyPeer;
        $this->ssl_verify_host = $verifyHost;
        return $this;
    }

    /**
     * Configure retry behavior (reserved for future implementation)
     * 
     * @param array<int> $retryOnHttpCodes
     */
    public function setRetries(int $maxRetries, int $retryDelayMs = 200, array $retryOnHttpCodes = []): self
    {
        // Retry functionality will be implemented in future version
        // Currently kept for API compatibility
        return $this;
    }

    /**
     * Enable/disable retry on network errors (reserved for future implementation)
     */
    public function retryOnNetworkError(bool $retry): self
    {
        // Retry functionality will be implemented in future version
        // Currently kept for API compatibility
        return $this;
    }

    /**
     * Set custom user agent
     */
    public function setUserAgent(string $userAgent): self
    {
        $this->userAgent = $userAgent;
        return $this;
    }

    // ---------------- Request Building Methods ----------------

    /**
     * Add a GET request to the queue
     * 
     * @param string $requestId Unique identifier for this request
     * @param string $url Request URL
     * @param array<string, mixed> $queryParams Query parameters
     * @param array<string, string> $headers Custom headers
     * @return self
     */
    public function addGet(string $requestId, string $url, array $queryParams = [], array $headers = []): self
    {
        $client = $this->getInternalClient();
        $client->addGet($requestId, $url, $queryParams, $headers);
        return $this;
    }

    /**
     * Add a POST request to the queue
     * 
     * @param string $requestId Unique identifier for this request
     * @param string $url Request URL
     * @param array<mixed> $postData POST data (will be JSON encoded)
     * @param array<string, string> $headers Custom headers
     * @return self
     */
    public function addPost(string $requestId, string $url, array $postData = [], array $headers = []): self
    {
        $client = $this->getInternalClient();
        $client->addPost($requestId, $url, $postData, $headers);
        return $this;
    }

    /**
     * Add a PUT request to the queue
     * 
     * @param string $requestId Unique identifier for this request
     * @param string $url Request URL
     * @param array<mixed> $putData PUT data (will be JSON encoded)
     * @param array<string, string> $headers Custom headers
     * @return self
     */
    public function addPut(string $requestId, string $url, array $putData = [], array $headers = []): self
    {
        $client = $this->getInternalClient();
        $client->addPut($requestId, $url, $putData, $headers);
        return $this;
    }

    /**
     * Add a POST form request (application/x-www-form-urlencoded)
     * 
     * @param string $requestId Unique identifier for this request
     * @param string $url Request URL
     * @param array<string, mixed> $formFields Form fields
     * @param array<string, string> $headers Custom headers
     * @return self
     */
    public function addPostForm(string $requestId, string $url, array $formFields = [], array $headers = []): self
    {
        $client = $this->getInternalClient();
        if (method_exists($client, 'addPostForm')) {
            $client->addPostForm($requestId, $url, $formFields, $headers);
        } else {
            // SwooleHttpClient doesn't have addPostForm, use addRequest with options
            $headers['Content-Type'] = 'application/x-www-form-urlencoded';
            $client->addRequest($requestId, $url, 'POST', $formFields, $headers, ['form' => true]);
        }
        return $this;
    }

    /**
     * Add a POST multipart request with files
     * 
     * @param string $requestId Unique identifier for this request
     * @param string $url Request URL
     * @param array<string, mixed> $formFields Form fields
     * @param array<string, string> $files Map of field => filePath
     * @param array<string, string> $headers Custom headers
     * @return self
     */
    public function addPostMultipart(string $requestId, string $url, array $formFields = [], array $files = [], array $headers = []): self
    {
        $client = $this->getInternalClient();
        if (method_exists($client, 'addPostMultipart')) {
            $client->addPostMultipart($requestId, $url, $formFields, $files, $headers);
        } else {
            // SwooleHttpClient doesn't have addPostMultipart, use addRequest with options
            $client->addRequest($requestId, $url, 'POST', $formFields, $headers, ['multipart' => true, 'files' => $files]);
        }
        return $this;
    }

    /**
     * Add a POST raw request
     * 
     * @param string $requestId Unique identifier for this request
     * @param string $url Request URL
     * @param string $rawBody Raw request body
     * @param string $contentType Content-Type header
     * @param array<string, string> $headers Custom headers
     * @return self
     */
    public function addPostRaw(string $requestId, string $url, string $rawBody, string $contentType, array $headers = []): self
    {
        $client = $this->getInternalClient();
        if (method_exists($client, 'addPostRaw')) {
            $client->addPostRaw($requestId, $url, $rawBody, $contentType, $headers);
        } else {
            // SwooleHttpClient doesn't have addPostRaw, use addRequest with options
            $headers['Content-Type'] = $contentType;
            $client->addRequest($requestId, $url, 'POST', [], $headers, ['raw' => $rawBody]);
        }
        return $this;
    }

    /**
     * Add a custom request with full control
     * 
     * @param string $requestId Unique identifier for this request
     * @param string $url Request URL
     * @param string $method HTTP method
     * @param array<mixed> $data Request data
     * @param array<string, string> $headers Custom headers
     * @param array<string, mixed> $options Custom options
     * @return self
     */
    public function addRequest(string $requestId, string $url, string $method = 'GET', array $data = [], array $headers = [], array $options = []): self
    {
        $client = $this->getInternalClient();
        $client->addRequest($requestId, $url, $method, $data, $headers, $options);
        return $this;
    }

    /**
     * Set response callback for a specific request
     * 
     * @param string $requestId Request identifier
     * @param callable $callback Callback function(response, requestId)
     * @return self
     */
    public function onResponse(string $requestId, callable $callback): self
    {
        $client = $this->getInternalClient();
        $client->onResponse($requestId, $callback);
        return $this;
    }

    // ---------------- Execution Methods ----------------

    /**
     * Execute all queued requests concurrently
     * 
     * @return array<string, array{success: bool, body: string|false, http_code: int, error: string, duration: float}>
     */
    public function executeAll(): array
    {
        $client = $this->getInternalClient();
        $results = $client->executeAll();
        
        // Normalize results to match expected format (package may return more detailed format)
        return $this->normalizeResults($results);
    }

    /**
     * Execute requests and wait for all to complete (alias for executeAll)
     * 
     * @return array<string, array{success: bool, body: string|false, http_code: int, error: string, duration: float}>
     */
    public function waitForAll(): array
    {
        return $this->executeAll();
    }

    /**
     * Fire and forget - Execute requests in background without blocking
     * 
     * This method is perfect for APM logging, analytics, or any non-critical
     * background tasks. It will NOT block your main application response.
     * 
     * For Apache/Nginx: Uses fastcgi_finish_request() to send response first
     * For OpenSwoole: Executes in background using native coroutines
     * 
     * @return bool True if background execution was initiated
     */
    public function fireAndForget(): bool
    {
        $client = $this->getInternalClient();
        return $client->fireAndForget();
    }

    /**
     * Clear the request queue
     * 
     * @return self
     */
    public function clearQueue(): self
    {
        $client = $this->getInternalClient();
        $client->clearQueue();
        return $this;
    }

    /**
     * Get queue size
     */
    public function getQueueSize(): int
    {
        $client = $this->getInternalClient();
        return $client->getQueueSize();
    }

    // ---------------- Internal Client Management ----------------

    /**
     * Get or create internal HTTP client instance with environment detection
     * 
     * @return AsyncHttpClient|SwooleHttpClient
     */
    private function getInternalClient(): AsyncHttpClient|SwooleHttpClient
    {
        if ($this->internalClient === null) {
            // Use WebserverDetector to choose implementation
            if (WebserverDetector::isSwoole()) {
                $this->internalClient = new SwooleHttpClient();
            } else {
                $this->internalClient = new AsyncHttpClient();
            }
            
            // Copy configuration
            $this->syncConfigurationToInternal();
        }
        
        // PHPStan: internalClient is guaranteed to be non-null after initialization above
        /** @var AsyncHttpClient|SwooleHttpClient $client */
        $client = $this->internalClient;
        return $client;
    }

    /**
     * Sync configuration from this instance to internal client
     */
    private function syncConfigurationToInternal(): void
    {
        if ($this->internalClient === null) {
            return;
        }

        // Sync timeouts
        $this->internalClient->setTimeouts($this->connect_timeout, $this->timeout);

        // Sync SSL
        if ($this->ssl_cert || $this->ssl_key || $this->ssl_ca) {
            $this->internalClient->setSsl(
                $this->ssl_cert,
                $this->ssl_key,
                $this->ssl_ca,
                $this->ssl_verify_peer,
                $this->ssl_verify_host
            );
        }

        // Sync max concurrency
        $this->internalClient->setMaxConcurrency($this->maxConcurrency);

        // Sync user agent
        $this->internalClient->setUserAgent($this->userAgent);
    }

    /**
     * Normalize results from package to match expected format
     * 
     * @param array<string, array{success: bool, body: string|false, http_code: int, error: string, duration: float, exception?: mixed, exception_type?: string|null}> $packageResults
     * @return array<string, array{success: bool, body: string|false, http_code: int, error: string, duration: float}>
     */
    private function normalizeResults(array $packageResults): array
    {
        $normalized = [];
        foreach ($packageResults as $requestId => $result) {
            $normalized[$requestId] = [
                'success' => $result['success'],
                'body' => $result['body'],
                'http_code' => $result['http_code'],
                'error' => $result['error'],
                'duration' => $result['duration']
            ];
        }
        return $normalized;
    }
}