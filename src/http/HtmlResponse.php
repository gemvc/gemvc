<?php

declare(strict_types=1);

namespace Gemvc\Http;

/**
 * HTML HTTP response for system pages and auto-generated API documentation.
 */
class HtmlResponse implements ResponseInterface
{
    private string $content;
    private int $status;
    /** @var array<string, string> */
    private array $headers;

    /**
     * @param array<string, string> $headers
     */
    public function __construct(string $content, int $status = 200, array $headers = [])
    {
        $this->content = $content;
        $this->status = $status;
        $this->headers = array_merge(['Content-Type' => 'text/html'], $headers);
    }

    /**
     * Get the HTTP status code of this HTML response.
     */
    public function getStatusCode(): int
    {
        return $this->status;
    }

    /**
     * Show the response in Swoole
     * 
     * @param \OpenSwoole\HTTP\Response $response The Swoole response object
     */
    public function showSwoole($response): void
    {
        foreach ($this->headers as $key => $value) {
            $response->header($key, $value);
        }
        $response->status($this->status);
        $response->end($this->content);
    }

    /**
     * Emit the response in Apache, Nginx PHP-FPM, or FrankenPHP.
     */
    public function show(): void
    {
        // Set status code
        http_response_code($this->status);
        
        // Set headers
        foreach ($this->headers as $key => $value) {
            header("$key: $value");
        }
        
        // Output content
        echo $this->content;
    }

    /**
     * @param array<string, string> $headers
     */
    public static function create(string $content, int $status = 200, array $headers = []): self
    {
        return new self($content, $status, $headers);
    }
} 