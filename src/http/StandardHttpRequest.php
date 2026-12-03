<?php

declare(strict_types=1);

namespace Gemvc\Http;

use Gemvc\Http\Request;

/**
 * Standard HTTP request adapter for classic PHP SAPIs (Apache, Nginx PHP-FPM, FrankenPHP).
 *
 * Reads PHP superglobals and raw input into a unified {@see Request} without mutating
 * superglobals or HTML-encoding REST payloads.
 * Prefer this name over the legacy {@see ApacheRequest} alias.
 */
class StandardHttpRequest
{
    public Request $request;

    /** Raw request body (read once; php://input can only be read once per request) */
    private string $rawInput = '';

    /**
     * @param string|null $rawInput Optional raw body override (primarily for testing; reads php://input when null)
     */
    public function __construct(?string $rawInput = null)
    {
        $this->rawInput = $rawInput ?? (string) file_get_contents('php://input');

        $this->request = new Request();
        $this->request->rawBody = $this->rawInput;
        $this->request->requestedUrl = $this->sanitizeRequestURI();
        $this->request->requestMethod = $this->getRequestMethod();
        $this->request->userMachine = $this->getUserAgent();
        $this->request->remoteAddress = $this->getRemoteAddress();
        $this->request->queryString = $this->getQueryString();
        $this->request->post = $this->parsePostPayload();
        $this->request->get = $this->parseGetPayload();
        $this->request->put = $this->parseBodyPayload();
        $this->request->patch = $this->parseBodyPayload();
        $this->request->files = [];
        if (isset($_FILES['file']) && is_array($_FILES['file'])) {
            $this->request->files = $_FILES['file'];
        }
        $this->getAuthHeader();
        $this->setHeaders();
    }

    private function getContentType(): string
    {
        $contentType = $_SERVER['CONTENT_TYPE'] ?? $_SERVER['HTTP_CONTENT_TYPE'] ?? '';
        return is_string($contentType) ? $contentType : '';
    }

    private function isJsonContentType(): bool
    {
        $contentType = $this->getContentType();
        return $contentType !== '' && stripos($contentType, 'application/json') !== false;
    }

    /**
     * @return array<mixed>
     */
    private function parsePostPayload(): array
    {
        if (empty($_POST) && $this->isJsonContentType() && $this->rawInput !== '') {
            $jsonData = json_decode($this->rawInput, true);
            if (json_last_error() === JSON_ERROR_NONE && is_array($jsonData)) {
                return $this->normalizeArrayRecursive($jsonData);
            }
        }

        return $this->normalizeArrayRecursive($_POST);
    }

    /**
     * @return array<mixed>
     */
    private function parseGetPayload(): array
    {
        $getParams = $this->normalizeArrayRecursive($_GET);
        // Remove '_gemvc_url_path' parameter added by Apache rewrite rule - it's not used by the framework
        // The framework uses $this->request->requestedUrl from $_SERVER['REQUEST_URI'] instead
        // Using '_gemvc_url_path' (with framework prefix) prevents conflicts with developer parameters like 'url'
        if (isset($getParams['_gemvc_url_path'])) {
            unset($getParams['_gemvc_url_path']);
        }
        return $getParams;
    }

    /**
     * Parse raw request body for PUT / PATCH requests (JSON or form-urlencoded).
     *
     * @return array<mixed>|null
     */
    private function parseBodyPayload(): ?array
    {
        if ($this->rawInput === '') {
            return null;
        }

        if ($this->isJsonContentType()) {
            $jsonData = json_decode($this->rawInput, true);
            if (json_last_error() === JSON_ERROR_NONE && is_array($jsonData)) {
                return empty($jsonData) ? null : $this->normalizeArrayRecursive($jsonData);
            }
            return null;
        }

        parse_str($this->rawInput, $parsed);
        if (empty($parsed)) {
            return null;
        }
        return $this->normalizeArrayRecursive($parsed);
    }

    private function getQueryString(): string
    {
        if (isset($_SERVER['QUERY_STRING']) && is_string($_SERVER['QUERY_STRING'])) {
            return $this->normalizeString($_SERVER['QUERY_STRING']);
        }
        return '';
    }

    private function sanitizeRequestURI(): string
    {
        if (isset($_SERVER['REQUEST_URI']) && is_string($_SERVER['REQUEST_URI'])) {
            $trimmed = trim($_SERVER['REQUEST_URI']);
            $filtered = filter_var($trimmed, FILTER_SANITIZE_URL);
            if ($filtered !== false) {
                return $filtered;
            }
            return '';
        }
        return '';
    }

    /**
     * Recursively normalize array values (trim and strip null bytes from strings without HTML-encoding REST payloads).
     *
     * @param array<mixed, mixed> $data
     * @return array<mixed, mixed>
     */
    private function normalizeArrayRecursive(array $data): array
    {
        $out = [];
        foreach ($data as $key => $value) {
            if (is_string($value)) {
                $out[$key] = $this->normalizeString($value);
            } elseif (is_array($value)) {
                $out[$key] = $this->normalizeArrayRecursive($value);
            } else {
                $out[$key] = $value;
            }
        }
        return $out;
    }

    /**
     * Normalize a REST input string: strip null bytes and trim surrounding whitespace.
     * Does NOT HTML-encode characters (XSS prevention belongs at HTML output encoding, not REST input).
     */
    private function normalizeString(string $input): string
    {
        return trim(str_replace("\0", '', $input));
    }

    /**
     * Sanitize an HTTP header value: strip CR, LF, and null bytes to prevent header injection.
     */
    private function sanitizeHeaderValue(string $input): string
    {
        return trim(str_replace(["\r", "\n", "\0"], '', $input));
    }

    private function getUserAgent(): string
    {
        if (isset($_SERVER['HTTP_USER_AGENT']) && is_string($_SERVER['HTTP_USER_AGENT'])) {
            return $this->sanitizeHeaderValue($_SERVER['HTTP_USER_AGENT']);
        }
        return 'undetected';
    }

    private function getRemoteAddress(): string
    {
        if (isset($_SERVER['REMOTE_ADDR']) && is_string($_SERVER['REMOTE_ADDR'])) {
            if (filter_var($_SERVER['REMOTE_ADDR'], FILTER_VALIDATE_IP)) {
                return $_SERVER['REMOTE_ADDR'];
            }
            return 'invalid_remote_address_ip_format';
        }
        return 'unsetted_remote_address';
    }

    private function getRequestMethod(): string
    {
        if (isset($_SERVER['REQUEST_METHOD']) && is_string($_SERVER['REQUEST_METHOD'])) {
            $method = strtoupper(trim($_SERVER['REQUEST_METHOD']));
            $allowedMethods = ['GET', 'POST', 'PUT', 'DELETE', 'PATCH', 'OPTIONS', 'HEAD'];
            if (in_array($method, $allowedMethods, true)) {
                return $method;
            }
            return ''; // Invalid request method
        }
        return '';
    }

    private function getAuthHeader(): void
    {
        if (isset($_SERVER['HTTP_AUTHORIZATION']) && is_string($_SERVER['HTTP_AUTHORIZATION'])) {
            $this->request->authorizationHeader = $this->sanitizeHeaderValue($_SERVER['HTTP_AUTHORIZATION']);
            return;
        }
        // If the "Authorization" header is empty, check for the "REDIRECT_HTTP_AUTHORIZATION" header as well.
        if (isset($_SERVER['REDIRECT_HTTP_AUTHORIZATION']) && is_string($_SERVER['REDIRECT_HTTP_AUTHORIZATION'])) {
            $this->request->authorizationHeader = $this->sanitizeHeaderValue($_SERVER['REDIRECT_HTTP_AUTHORIZATION']);
            return;
        }
        $this->request->authorizationHeader = null;
    }

    /**
     * Set HTTP headers from $_SERVER (PSR-7 compatible)
     * Normalizes headers to lowercase keys for case-insensitive access
     */
    private function setHeaders(): void
    {
        /** @var array<string, string> $headers */
        $headers = [];

        // Extract HTTP_* headers from $_SERVER
        foreach ($_SERVER as $key => $value) {
            if (strpos($key, 'HTTP_') === 0) {
                // Convert HTTP_HEADER_NAME to header-name
                $headerName = str_replace('_', '-', substr($key, 5));
                $normalized = strtolower($headerName);
                $headers[$normalized] = is_string($value) ? $this->sanitizeHeaderValue($value) : '';
            }
        }

        // Handle special headers that don't use HTTP_ prefix
        if (isset($_SERVER['CONTENT_TYPE']) && is_string($_SERVER['CONTENT_TYPE'])) {
            $headers['content-type'] = $this->sanitizeHeaderValue($_SERVER['CONTENT_TYPE']);
        }

        if (isset($_SERVER['CONTENT_LENGTH']) && is_string($_SERVER['CONTENT_LENGTH'])) {
            $headers['content-length'] = $this->sanitizeHeaderValue($_SERVER['CONTENT_LENGTH']);
        }

        // Handle Authorization header (already handled in getAuthHeader, also expose in headers array)
        if (isset($_SERVER['HTTP_AUTHORIZATION']) && is_string($_SERVER['HTTP_AUTHORIZATION'])) {
            $headers['authorization'] = $this->sanitizeHeaderValue($_SERVER['HTTP_AUTHORIZATION']);
        } elseif (isset($_SERVER['REDIRECT_HTTP_AUTHORIZATION']) && is_string($_SERVER['REDIRECT_HTTP_AUTHORIZATION'])) {
            $headers['authorization'] = $this->sanitizeHeaderValue($_SERVER['REDIRECT_HTTP_AUTHORIZATION']);
        }

        $this->request->headers = $headers;
    }
}