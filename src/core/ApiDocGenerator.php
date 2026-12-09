<?php

declare(strict_types=1);

namespace Gemvc\Core;

use Gemvc\Core\Documentation\MockResponseFileLoader;
use Gemvc\Core\Documentation\ResponseExampleResolver;
use Gemvc\Helper\ProjectHelper;
use Gemvc\Response\Contracts\DocumentableResponseInterface;
use Gemvc\Response\Contracts\ResponseDocSpec;
use ReflectionClass;
use ReflectionMethod;
use ReflectionNamedType;

/**
 * Reflects `app/api/*` services to extract `@http` endpoints, sanitization/validation schemas
 * (`define*Schema`, `validateOrFail`, `validatePosts`, `validateString*`, `filterable`, `findable`, `sortable`),
 * and response examples ({@see \Gemvc\Core\Documentation\ResponseExampleResolver} + {@see DocumentableResponseInterface}).
 *
 * @deprecated since 5.20.0 Install `gemvc/documentation` (`Gemvc\Documentation\ApiDocGenerator`) for standalone auto-documentation with OpenAPI 3.1 and Postman 2.1 export. Kept in 5.x for backward compatibility.
 */
class ApiDocGenerator
{
    /**
     * Framework base service classes whose own public helper methods must not be documented as endpoints.
     *
     * @var list<class-string<ApiService>>
     */
    private const FRAMEWORK_SERVICE_CLASSES = [
        ApiService::class,
        ProtectedApiService::class,
        SwooleApiService::class,
        ProtectedSwooleApiService::class,
    ];

    /**
     * @var array<string, array{
     *     description: string,
     *     endpoints: array<string, array{
     *         method: string,
     *         url: string,
     *         description: string,
     *         example: string,
     *         parameters?: array<string, array{type: string, required: bool}>,
     *         get_parameters?: array<string, array{type: string, required: bool}>,
     *         urlparams?: array<string, array{type: string, required: bool}>,
     *         query_parameters?: array<string, array<string, array{type: string, required: bool}>>,
     *         response?: string,
     *         response_media_type?: string,
     *         response_syntax?: string,
     *         response_is_streaming?: bool,
     *         response_is_binary?: bool,
     *         response_headers?: array<string, string>
     *     }>
     * }>
     */
    private array $docs = [];
    private string $apiPath;

    public function __construct(string $apiPath = 'app/api')
    {
        if (!is_dir($apiPath) && $apiPath === 'app/api') {
            try {
                $resolved = ProjectHelper::appDir() . DIRECTORY_SEPARATOR . 'api';
                if (is_dir($resolved)) {
                    $apiPath = $resolved;
                }
            } catch (\Throwable) {
                // Fall through to standard RuntimeException below
            }
        }

        $this->apiPath = $apiPath;

        if (!is_dir($this->apiPath)) {
            throw new \RuntimeException(sprintf('API directory "%s" does not exist', $this->apiPath));
        }
    }

    /**
     * @return array<string, array{
     *     description: string,
     *     endpoints: array<string, array{
     *         method: string,
     *         url: string,
     *         description: string,
     *         parameters?: array<string, array{type: string, required: bool}>,
     *         urlparams?: array<string, array{type: string, required: bool}>,
     *         query_parameters?: array<string, array<string, array{type: string, required: bool}>>,
     *         response?: string
     *     }>
     * }>
     */
    public function generate(): array
    {
        $apiFiles = $this->scanApiDirectory();
        
        foreach ($apiFiles as $file) {
            $this->processApiClass($file);
        }

        return $this->docs;
    }

    /**
     * @return array<int, string>
     */
    private function scanApiDirectory(): array
    {
        try {
            $files = [];
            $iterator = new \RecursiveIteratorIterator(
                new \RecursiveDirectoryIterator($this->apiPath)
            );

            foreach ($iterator as $file) {
                if ($file instanceof \SplFileInfo && $file->isFile() && $file->getExtension() === 'php') {
                    $files[] = $file->getPathname();
                }
            }

            return $files;
        } catch (\UnexpectedValueException $e) {
            throw new \RuntimeException(sprintf('Failed to scan API directory: %s', $e->getMessage()));
        }
    }

    private function processApiClass(string $filePath): void
    {
        $className = $this->getClassNameFromFile($filePath);
        if ($className === null || !class_exists($className)) {
            return;
        }

        // Narrow via the class name before reflecting so helpers receive ReflectionClass<ApiService>
        // (ReflectionClass is invariant; isSubclassOf() narrowing to ApiService&T breaks @param ReflectionClass<T>).
        if (!is_subclass_of($className, ApiService::class)) {
            return;
        }

        /** @var class-string<ApiService> $className */
        $reflection = new ReflectionClass($className);

        if ($reflection->isAbstract() || $reflection->isInterface() || $reflection->isTrait()) {
            return;
        }

        if ($this->isHidden($reflection)) {
            return;
        }

        $endpoint = $this->getEndpointName($reflection->getShortName());

        $this->docs[$endpoint] = [
            'description' => $this->getClassDocComment($reflection),
            'endpoints' => $this->getEndpoints($reflection)
        ];
    }

    /**
     * @param ReflectionClass<ApiService> $reflection
     */
    private function isHidden(ReflectionClass $reflection): bool
    {
        $docComment = $reflection->getDocComment();
        if ($docComment === false) {
            return false;
        }
        return str_contains($docComment, '@hidden');
    }

    private function getClassNameFromFile(string $filePath): ?string
    {
        $content = (string)file_get_contents($filePath);

        $matches = [];
        if (!preg_match('/namespace\s+(.+?);/s', $content, $matches)) {
            return null;
        }

        $namespace = trim($matches[1]);
        $className = basename($filePath, '.php');
        return $namespace . '\\' . $className;
    }

    private function getEndpointName(string $className): string
    {
        // Convert first character to lowercase, keep the rest as is
        return lcfirst($className);
    }

    /**
     * @param ReflectionClass<ApiService> $reflection
     * @return array<string, array{
     *     method: string,
     *     url: string,
     *     description: string,
     *     example: string,
     *     parameters?: array<string, array{type: string, required: bool}>,
     *     get_parameters?: array<string, array{type: string, required: bool}>,
     *     urlparams?: array<string, array{type: string, required: bool}>,
     *     query_parameters?: array<string, array<string, array{type: string, required: bool}>>,
     *     response?: string
     * }>
     */
    private function getEndpoints(ReflectionClass $reflection): array
    {
        $endpoints = [];
        $methods = $reflection->getMethods(ReflectionMethod::IS_PUBLIC);

        foreach ($methods as $method) {
            if ($method->isStatic() || str_starts_with($method->getName(), '__')) {
                continue;
            }

            if ($method->getNumberOfRequiredParameters() > 0) {
                continue;
            }

            $declaringClass = $method->getDeclaringClass()->getName();
            if (in_array($declaringClass, self::FRAMEWORK_SERVICE_CLASSES, true)) {
                continue;
            }

            $docComment = $method->getDocComment();
            if ($docComment !== false && str_contains($docComment, '@hidden')) {
                continue;
            }

            $endpoints[$method->getName()] = $this->getMethodDetails($method, $reflection);
        }

        return $endpoints;
    }

    /**
     * @param ReflectionClass<ApiService> $class
     * @return array{
     *     method: string,
     *     url: string,
     *     description: string,
     *     example: string,
     *     parameters?: array<string, array{type: string, required: bool}>,
     *     get_parameters?: array<string, array{type: string, required: bool}>,
     *     urlparams?: array<string, array{type: string, required: bool}>,
     *     query_parameters?: array<string, array<string, array{type: string, required: bool}>>,
     *     response?: string
     * }
     */
    private function getMethodDetails(ReflectionMethod $method, ReflectionClass $class): array
    {
        $details = [
            'method' => $this->getHttpMethodFromDoc($method),
            'url' => $this->getEndpointUrl($class->getShortName(), $method->getName()),
            'description' => $this->getMethodDocComment($method) ?: 'No description available',
            'example' => $this->getMethodExample($method) ?: 'No example documented by developer'
        ];

        // Get URL parameters from @urlparams
        $docComment = $method->getDocComment();
        if ($docComment !== false && preg_match('/@urlparams\s+(.+)$/m', $docComment, $matches)) {
            $urlParams = $this->parseUrlParams($matches[1]);
            if ($urlParams !== []) {
                $details['urlparams'] = $urlParams;
            }
        }

        // Parse @parameter annotations into urlparams so UI & Postman render them
        if (is_string($docComment) && preg_match_all('/@parameter\s+(\w+)\s+(\w+)\s+(required|optional)/', $docComment, $matches)) {
            $urlParams = $details['urlparams'] ?? [];
            for ($i = 0; $i < count($matches[1]); $i++) {
                $urlParams[$matches[1][$i]] = [
                    'type' => $matches[2][$i],
                    'required' => $matches[3][$i] === 'required'
                ];
            }
            $details['urlparams'] = $urlParams;
        }

        // Extract sanitization & validation schemas directly from method source (Single Source of Truth)
        $methodFile = $method->getFileName();
        $startLine = $method->getStartLine();
        $endLine = $method->getEndLine();
        if ($methodFile !== false && $startLine !== false && $endLine !== false) {
            $content = (string)file_get_contents($methodFile);

            $lines = explode("\n", $content);
            $methodContent = implode("\n", array_slice(
                $lines,
                $startLine - 1,
                $endLine - $startLine + 1
            ));

            // Body schemas: definePostSchema, definePutSchema, definePatchSchema, validateOrFail, validatePosts
            $bodyParams = $this->extractBodyParameters($methodContent);
            if ($bodyParams !== []) {
                $details['parameters'] = $bodyParams;
            }

            // GET schemas: defineGetSchema
            if (preg_match('/defineGetSchema\(\s*\[\s*(.*?)\s*\]\s*\)/s', $methodContent, $matches)) {
                $getParams = $this->parseValidationRules($matches[1]);
                if ($getParams !== []) {
                    $details['get_parameters'] = $getParams;
                }
            }

            // Query parameters from filterable, sortable, and findable (on any method, not just `list`)
            $queryParams = $this->parseQueryParameters($methodContent);
            if ($queryParams['filters'] !== [] || $queryParams['sort'] !== [] || $queryParams['search'] !== []) {
                $details['query_parameters'] = $queryParams;
            }
        }

        // 1. Primary convention: app/mockResponse/{Service}/{method}.{ext}
        $defaultSpec = $this->resolveDocumentableResponseSpec($method, []);
        $preferredSyntax = $defaultSpec?->syntaxHint;
        $mockDir = dirname($this->apiPath) . DIRECTORY_SEPARATOR . 'mockResponse';

        $mockFile = MockResponseFileLoader::load(
            $class->getShortName(),
            $method->getName(),
            is_dir($mockDir) ? $mockDir : null,
            $preferredSyntax,
        );

        if ($mockFile !== null) {
            $filePayload = $mockFile['extension'] === 'json'
                ? (json_decode($mockFile['content'], true) ?? $mockFile['content'])
                : $mockFile['content'];

            $docSpec = $this->resolveDocumentableResponseSpec($method, $filePayload);
            if ($docSpec !== null) {
                $details['response'] = $docSpec->exampleBody;
                $details['response_media_type'] = $docSpec->mediaType;
                $details['response_syntax'] = $docSpec->syntaxHint;
                $details['response_is_streaming'] = $docSpec->isStreaming;
                $details['response_is_binary'] = $docSpec->isBinary;
                if ($docSpec->headers !== []) {
                    $details['response_headers'] = $docSpec->headers;
                }
            } else {
                $details['response'] = $mockFile['content'];
                $details['response_syntax'] = $mockFile['extension'];
                $details['response_media_type'] = $mockFile['extension'] === 'json' ? 'application/json' : 'text/plain';
            }

            return $details;
        }

        // 2. Legacy PHP mockResponse() / app/response_example fallback (emits E_USER_DEPRECATED when overridden)
        $hasUserOverride = $this->hasUserMockResponseOverride($class);
        if ($hasUserOverride) {
            @trigger_error(
                sprintf(
                    '%s::mockResponse() is deprecated since GEMVC 5.21.0 and will be removed in 6.0.0; place a mock file in app/mockResponse/%s/%s.{ext} instead.',
                    $class->getMethod('mockResponse')->getDeclaringClass()->getName(),
                    $class->getShortName(),
                    $method->getName(),
                ),
                E_USER_DEPRECATED,
            );
        }

        // For non-JSON DocumentableResponseInterface without a user PHP override, prefer raw Table payload inference
        if (!$hasUserOverride && $defaultSpec !== null && $defaultSpec->syntaxHint !== ResponseDocSpec::SYNTAX_JSON) {
            $rawInferred = ResponseExampleResolver::inferRawPayload($class->getName(), $method->getName());
            $mockData = $rawInferred ?? [];
        } else {
            // ApiService always defines mockResponse(); subclasses may override it.
            $mockData = $class->getName()::mockResponse($method->getName());
        }

        $docSpec = $this->resolveDocumentableResponseSpec($method, $mockData);
        if ($docSpec !== null) {
            $details['response'] = $docSpec->exampleBody;
            $details['response_media_type'] = $docSpec->mediaType;
            $details['response_syntax'] = $docSpec->syntaxHint;
            $details['response_is_streaming'] = $docSpec->isStreaming;
            $details['response_is_binary'] = $docSpec->isBinary;
            if ($docSpec->headers !== []) {
                $details['response_headers'] = $docSpec->headers;
            }
        } else {
            $encoded = json_encode($mockData, JSON_PRETTY_PRINT);
            $details['response'] = $encoded === false ? '{}' : $encoded;
        }

        return $details;
    }

    /**
     * @param ReflectionClass<ApiService> $class
     */
    private function hasUserMockResponseOverride(ReflectionClass $class): bool
    {
        $declaring = $class->getMethod('mockResponse')->getDeclaringClass()->getName();
        return !in_array($declaring, self::FRAMEWORK_SERVICE_CLASSES, true);
    }

    /**
     * Resolve a {@see ResponseDocSpec} from the service method's declared return type when it implements
     * {@see DocumentableResponseInterface} (supports JSON, HTML, TOON, XML, CSV, File, AI Streaming, GraphQL, gRPC).
     */
    private function resolveDocumentableResponseSpec(ReflectionMethod $method, mixed $example): ?ResponseDocSpec
    {
        if ($example instanceof ResponseDocSpec) {
            return $example;
        }

        $returnType = $method->getReturnType();
        if (!($returnType instanceof ReflectionNamedType) || $returnType->isBuiltin()) {
            return null;
        }

        $typeName = $returnType->getName();
        if (!class_exists($typeName) || !is_subclass_of($typeName, DocumentableResponseInterface::class)) {
            return null;
        }

        return $typeName::documentExample($example);
    }

    /**
     * Extract body parameters from all GEMVC sanitization/validation calls inside a service method.
     *
     * Supports `definePostSchema()`, `definePutSchema()`, `definePatchSchema()`, `validateOrFail()`,
     * `validatePosts()`, and enriches string length constraints from `validateStringPosts()` / `validateStringOrFail()`.
     *
     * @return array<string, array{type: string, required: bool}>
     */
    private function extractBodyParameters(string $methodContent): array
    {
        $parameters = [];

        if (preg_match_all('/(?:definePostSchema|definePutSchema|definePatchSchema|validateOrFail|validatePosts)\(\s*\[\s*(.*?)\s*\]\s*\)/s', $methodContent, $allMatches)) {
            foreach ($allMatches[1] as $rawRules) {
                foreach ($this->parseValidationRules($rawRules) as $name => $rule) {
                    $parameters[$name] = $rule;
                }
            }
        }

        // Enrich with string length constraints from validateStringPosts / validateStringOrFail
        if (preg_match_all('/(?:validateStringPosts|validateStringOrFail)\(\s*\[\s*(.*?)\s*\]\s*\)/s', $methodContent, $lengthMatches)) {
            foreach ($lengthMatches[1] as $rawLengthRules) {
                foreach ($this->parseValidationRules($rawLengthRules) as $name => $constraint) {
                    $suffix = $this->formatLengthConstraint($constraint['type']);
                    if (isset($parameters[$name])) {
                        if ($suffix !== '' && !str_contains($parameters[$name]['type'], $suffix)) {
                            $parameters[$name]['type'] .= ' ' . $suffix;
                        }
                    } else {
                        $parameters[$name] = [
                            'type' => $suffix !== '' ? 'string ' . $suffix : 'string',
                            'required' => false,
                        ];
                    }
                }
            }
        }

        return $parameters;
    }

    /**
     * Format a GEMVC min|max string length constraint (e.g. "3|15", "8|", "|20") for documentation display.
     */
    private function formatLengthConstraint(string $constraint): string
    {
        if (!str_contains($constraint, '|')) {
            return '';
        }

        [$min, $max] = explode('|', $constraint, 2);
        $min = trim($min);
        $max = trim($max);

        if ($min !== '' && $max !== '') {
            return "(length: {$min}..{$max})";
        }
        if ($min !== '') {
            return "(min: {$min})";
        }
        if ($max !== '') {
            return "(max: {$max})";
        }

        return '';
    }

    private function getHttpMethodFromDoc(ReflectionMethod $method): string
    {
        $docComment = $method->getDocComment();
        if (!is_string($docComment)) {
            return 'POST';
        }
        if (preg_match('/@http\s+(GET|POST|PUT|DELETE|PATCH)/i', $docComment, $matches)) {
            return strtoupper($matches[1]);
        }
        return 'POST'; // default to POST if no method specified
    }

    private function getEndpointUrl(string $className, string $methodName): string
    {
        $baseUrl = $this->getEndpointName($className);
        return "/{$baseUrl}/{$methodName}";
    }

    /**
     * @return array<string, array{type: string, required: bool}>
     */
    private function parseValidationRules(string $rules): array
    {
        $parameters = [];
        // Updated pattern to handle whitespace and different quote styles
        preg_match_all("/['\"]([^'\"]+)['\"]\\s*=>\\s*['\"]([^'\"]*)['\"]/", $rules, $matches);

        for ($i = 0; $i < count($matches[1]); $i++) {
            $name = $matches[1][$i];
            $type = $matches[2][$i];
            $required = !str_starts_with($name, '?');
            $name = ltrim($name, '?');

            $parameters[$name] = [
                'type' => $type,
                'required' => $required
            ];
        }

        return $parameters;
    }

    /**
     * @return array<string, array<string, array{type: string, required: bool}>>
     */
    private function parseQueryParameters(string $content): array
    {
        $params = [
            'filters' => [],
            'sort' => [],
            'search' => []
        ];

        // Parse filterable parameters
        if (preg_match('/filterable\(\s*\[\s*(.*?)\s*\]\s*\)/s', $content, $matches)) {
            $params['filters'] = $this->parseValidationRulesAsOptional($matches[1]);
        }

        // Parse sortable parameters (supports both list ['id', 'name'] and associative ['id' => 'int'])
        if (preg_match('/sortable\(\s*\[\s*(.*?)\s*\]\s*\)/s', $content, $matches)) {
            $params['sort'] = $this->parseSortableParameters($matches[1]);
        }

        // Parse findable parameters
        if (preg_match('/findable\(\s*\[\s*(.*?)\s*\]\s*\)/s', $content, $matches)) {
            $params['search'] = $this->parseValidationRulesAsOptional($matches[1]);
        }

        return $params;
    }

    /**
     * Parse `sortable([...])` entries in either list form (`['id', 'name']`) or associative form (`['id' => 'int']`).
     *
     * @return array<string, array{type: string, required: bool}>
     */
    private function parseSortableParameters(string $rules): array
    {
        $assoc = $this->parseValidationRulesAsOptional($rules);
        if ($assoc !== []) {
            return $assoc;
        }

        $parameters = [];
        preg_match_all("/['\"]([^'\"]+)['\"]/", $rules, $matches);
        foreach ($matches[1] as $field) {
            $name = ltrim(trim($field), '?');
            if ($name === '') {
                continue;
            }
            $parameters[$name] = [
                'type' => 'asc|desc',
                'required' => false,
            ];
        }

        return $parameters;
    }

    /**
     * @return array<string, array{type: string, required: bool}>
     */
    private function parseValidationRulesAsOptional(string $rules): array
    {
        $parameters = [];
        preg_match_all("/['\"]([^'\"]+)['\"]\\s*=>\\s*['\"]([^'\"]+)['\"]/", $rules, $matches);

        for ($i = 0; $i < count($matches[1]); $i++) {
            $name = $matches[1][$i];
            $type = $matches[2][$i];
            $name = ltrim($name, '?');

            $parameters[$name] = [
                'type' => $type,
                'required' => false  // All query parameters are optional
            ];
        }

        return $parameters;
    }

    /**
     * @param ReflectionClass<ApiService> $reflection
     */
    private function getClassDocComment(ReflectionClass $reflection): string
    {
        $docComment = $reflection->getDocComment();
        return $this->formatDocComment($docComment === false ? null : $docComment);
    }

    private function getMethodDocComment(ReflectionMethod $method): string
    {
        $docComment = $method->getDocComment();
        if ($docComment === false) return '';
        
        // Look for @description tag and capture only the description text
        if (preg_match('/@description\s+([^\n@]+)/', $docComment, $matches)) {
            return trim($matches[1]);
        }
        
        return '';  // Return empty if no description found
    }

    private function getMethodExample(ReflectionMethod $method): string
    {
        $docComment = $method->getDocComment();
        if ($docComment === false) return '';
        
        // Look for @example tag and capture the example text
        if (preg_match('/@example\s+([^\n@]+)/', $docComment, $matches)) {
            return trim($matches[1]);
        }
        
        return '';  // Return empty if no example found
    }

    private function formatDocComment(?string $docComment): string
    {
        if ($docComment === null) return '';
        
        // Remove comment markers and extra whitespace
        $docComment = preg_replace('/^\s*\/\*+\s*|^\s*\*+\/\s*|^\s*\*\s*/m', '', $docComment);
        return trim($docComment ?? '');
    }

    /**
     * @return array<string, array{type: string, required: bool}>
     */
    private function parseUrlParams(string $params): array
    {
        $parameters = [];
        $parts = explode(',', $params);
        
        foreach ($parts as $part) {
            $part = trim($part);
            if (preg_match('/(\?)?([^=]+)=(\w+)/', $part, $matches)) {
                $required = empty($matches[1]); // If ? is present, it's optional
                $name = trim($matches[2]);
                $type = trim($matches[3]);
                
                $parameters[$name] = [
                    'type' => $type,
                    'required' => $required
                ];
            }
        }

        return $parameters;
    }

} 
