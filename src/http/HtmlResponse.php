<?php

declare(strict_types=1);

namespace Gemvc\Http;

use Gemvc\Response\Contracts\DocumentableResponseInterface;
use Gemvc\Response\Contracts\ResponseDocSpec;

/**
 * Legacy minimal HTML HTTP response for system pages and auto-generated API documentation.
 *
 * @deprecated since 5.21.1 GEMVC core is pure REST API (`gemvc/response-json`). For web pages,
 *             XSS-safe templating, layouts, and data injection, install `gemvc/response-html`
 *             (`composer require gemvc/response-html` → `Gemvc\Response\Html\HtmlResponse`).
 *             Kept in 5.x for backward compatibility (`dev-ui` / system pages); will be removed in 6.0.0.
 */
class HtmlResponse implements ResponseInterface, DocumentableResponseInterface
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

    public function getContentType(): string
    {
        return $this->headers['Content-Type'] ?? self::mediaType();
    }

    /**
     * @return array<string, string>
     */
    public function getHeaders(): array
    {
        return $this->headers;
    }

    public static function mediaType(): string
    {
        return 'text/html';
    }

    public static function documentExample(mixed $example, int $statusCode = 200): ResponseDocSpec
    {
        if (is_string($example) && $example !== '') {
            $body = $example;
        } elseif (is_array($example) && $example !== []) {
            $encoded = json_encode($example, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE);
            $body = is_string($encoded) ? $encoded : '<!DOCTYPE html><html><body></body></html>';
        } else {
            $body = '<!DOCTYPE html><html><body></body></html>';
        }

        return new ResponseDocSpec(
            mediaType: self::mediaType(),
            syntaxHint: ResponseDocSpec::SYNTAX_HTML,
            exampleBody: $body,
            statusCode: $statusCode,
        );
    }

    /**
     * Show the response in Swoole
     * 
     * @param object $response The Swoole response object
     */
    public function showSwoole(object $response): void
    {
        if (method_exists($response, 'header')) {
            foreach ($this->headers as $key => $value) {
                $response->header($key, $value);
            }
        }
        if (method_exists($response, 'status')) {
            $response->status($this->status);
        }
        if (method_exists($response, 'end')) {
            $response->end($this->content);
        }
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