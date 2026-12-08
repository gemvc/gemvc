<?php

declare(strict_types=1);

namespace Gemvc\Core;

use Gemvc\Http\Request;
use Gemvc\Http\Response;
use Gemvc\Http\JsonResponse;
use Gemvc\Core\Apm\ApmTracingTrait;
use Gemvc\Core\Documentation\ResponseExampleResolver;


/**
 * Base class for all API services (Apache, Nginx PHP-FPM, FrankenPHP, and OpenSwoole).
 *
 * Layer 1 (public service contract): owns auth, authorization, schema validation,
 * rate limiting, and auto API docs (`@http` + `mockResponse()`), then delegates to a Controller
 * via {@see callController()} or magic `$this->UserController->method()`.
 *
 * Shared auth, rate-limit, and callController live in {@see ApiServiceSharedTrait}.
 * Prefer {@see ProtectedApiService} for authenticated CRUD; {@see SwooleApiService} /
 * {@see ProtectedSwooleApiService} are deprecated aliases.
 *
 * @property Request $request
 * @property-read mixed $errors
 *
 * Magic Properties for Controllers:
 * @property-read \Gemvc\Core\ControllerTracingProxy $UserController  Access App\Controller\UserController
 * @property-read \Gemvc\Core\ControllerTracingProxy $ProfileController Access App\Controller\ProfileController
 * @property-read \Gemvc\Core\ControllerTracingProxy $AnyController   Access App\Controller\AnyController
 */
class ApiService
{
    use ApmTracingTrait;
    use ApiServiceSharedTrait;

    protected Request $request;

    /**
     * @deprecated Use $errors array and GemvcError instead
     * Kept for backward compatibility - will be removed in future version
     */
    public ?string $error = null;

    /**
     * @var array<GemvcError>
     */
    protected array $errors = [];

    public function __construct(Request $request)
    {
        $this->errors = [];
        $this->request = $request;

        // APM is initialized in Bootstrap/SwooleBootstrap, available via $request->apm
    }

    /**
     * Add an error to the errors array
     *
     * @param string $message Error message
     * @param int $httpCode HTTP status code (default: 400)
     * @return void
     */
    protected function addError(string $message, int $httpCode = 400): void
    {
        $this->errors[] = new GemvcError($message, $httpCode, __FILE__, __LINE__);
    }

    /**
     * Get all errors as GemvcError array
     *
     * @return array<GemvcError>
     */
    public function getErrors(): array
    {
        return $this->errors;
    }

    /**
     * Check if there are any errors
     *
     * @return bool True if errors exist, false otherwise
     */
    public function hasErrors(): bool
    {
        return !empty($this->errors);
    }

    /**
     * Clear all errors
     *
     * @return void
     */
    public function clearErrors(): void
    {
        $this->errors = [];
    }

    /**
     * Default index method - returns welcome message for the service
     *
     * @return JsonResponse Welcome response with service name
     */
    public function index(): JsonResponse
    {
        $parts = explode('\\', static::class);
        $name = end($parts);
        return Response::success("welcome to $name service");
    }

    /**
     * Validates POST data against a schema.
     *
     * Preferred cross-runtime helper (Apache/Nginx/FrankenPHP/OpenSwoole): throws on failure.
     * Prefer {@see Request::definePostSchema()} + {@see Request::returnResponse()} for the
     * canonical bool path, or this method when you want throw-style like requireAuth().
     *
     * @param array<string> $post_schema Define Post Schema to validation
     * @return void
     * @throws ValidationException If validation fails (HTTP 400)
     *
     * @example $this->validateOrFail(['email'=>'email' , 'id'=>'int' , '?name' => 'string']);
     */
    protected function validateOrFail(array $post_schema): void
    {
        $this->validatePosts($post_schema);
    }

    /**
     * Validates string lengths in POST data; throws on failure (cross-runtime).
     *
     * @param array<string> $post_string_schema 'field' => 'min|max'
     * @return void
     * @throws ValidationException If validation fails (HTTP 400)
     */
    protected function validateStringOrFail(array $post_string_schema): void
    {
        $this->validateStringPosts($post_string_schema);
    }

    /**
     * Validates POST data against a schema (prefix `?` marks optional fields).
     *
     * @param array<string> $post_schema Define Post Schema to validation
     * @return void
     * @throws ValidationException If validation fails (HTTP 400)
     *
     * @example validatePosts(['email'=>'email' , 'id'=>'int' , '?name' => 'string'])
     */
    protected function validatePosts(array $post_schema): void
    {
        if (!$this->request->definePostSchema($post_schema)) {
            $errorMessage = $this->request->error ?? 'Validation failed';
            throw new ValidationException($errorMessage, 400);
        }
    }

    /**
     * Validates string lengths in POST data against min and max constraints
     *
     * @param array<string> $post_string_schema Array where keys are post name and values are strings in the format "min-value|max-value" (optional)
     * @return void
     * @throws ValidationException If validation fails (HTTP 400)
     *
     * @example validateStringPosts([
     *     'username' => '3|15',  // Min length 3, max length 15
     *     'password' => '8|',    // Min length 8, no max limit
     *     'nickname' => '|20',   // No min limit, max length 20
     *     'bio' => '',           // No min or max limit
     * ])
     */
    protected function validateStringPosts(array $post_string_schema): void
    {
        if (!$this->request->validateStringPosts($post_string_schema)) {
            $errorMessage = $this->request->error ?? 'String validation failed';
            throw new ValidationException($errorMessage, 400);
        }
    }

    /**
     * Parse JSON POST data if Content-Type is application/json
     *
     * Helper method to handle JSON POST parsing when framework doesn't auto-parse.
     * Checks if request->post is empty, then attempts to parse JSON from php://input
     * if Content-Type is application/json.
     *
     * @return void
     */
    public function parseJsonPostData(): void
    {
        if (empty($this->request->post)) {
            $contentType = $this->request->getHeader('content-type')
                ?? $_SERVER['CONTENT_TYPE']
                ?? $_SERVER['HTTP_CONTENT_TYPE']
                ?? '';

            $contentTypeStr = is_string($contentType) ? $contentType : '';
            if ($contentTypeStr !== '' && strpos(strtolower($contentTypeStr), 'application/json') !== false) {
                $rawInput = $this->request->rawBody !== ''
                    ? $this->request->rawBody
                    : file_get_contents('php://input');
                if (is_string($rawInput) && $rawInput !== '') {
                    $jsonData = json_decode($rawInput, true);
                    if (json_last_error() === JSON_ERROR_NONE && is_array($jsonData)) {
                        $this->request->post = $jsonData;
                    }
                }
            }
        }
    }

    /**
     * Legacy documentation example hook for one API method.
     *
     * @deprecated since 5.21.0 Place format-native mock files in `app/mockResponse/{Service}/{method}.{ext}`
     *             (e.g. `app/mockResponse/User/create.json`, `app/mockResponse/Agent/catalog.toon`) or rely on
     *             automatic `Table::payloadFields()` inference. `mockResponse()` will be removed in 6.0.0.
     * @return array<string, mixed>
     */
    public static function mockResponse(string $method): array
    {
        return ResponseExampleResolver::resolve(static::class, $method);
    }

}
